#!/usr/bin/env python3
"""Run real PHP HTTP routes against a fresh, socket-only synthetic MariaDB.

Never reads project config.php, a real database, or actual visitor uploads.
The fixture creates an isolated session-only login route that is not deployed.
"""
import argparse
import base64
import concurrent.futures
import csv
import http.cookiejar
import io
import os
from pathlib import Path
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

ROOT = Path(__file__).resolve().parents[1]
FILES = [
    "src/auth.php", "src/header.php", "src/private_uploads.php", "src/qr_pass.php",
    "src/pre_registration.php", "src/report_filters.php", "src/csv_safety.php",
    "public/save_visitor.php", "public/add_visitor.php", "public/pre_reg_list.php",
    "public/download_visitor_file.php", "public/visitors_history.php", "public/export_csv.php",
]
PNG = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1EAAAAASUVORK5CYII=")
PDF = b"%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"

SCHEMA = """
CREATE DATABASE vms_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE vms_fixture;
CREATE TABLE pre_registrations (
    id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(200), mobile VARCHAR(100),
    email VARCHAR(200), address VARCHAR(200), purpose VARCHAR(200),
    person_to_meet VARCHAR(200), department VARCHAR(100),
    visit_date DATE NOT NULL, status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING'
) ENGINE=InnoDB;
CREATE TABLE visitors (
    id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(200), mobile VARCHAR(100),
    email VARCHAR(200), address VARCHAR(200), purpose VARCHAR(200),
    person_to_meet VARCHAR(200), department VARCHAR(100),
    in_time DATETIME, out_time DATETIME NULL, status ENUM('IN','OUT'),
    id_proof_type VARCHAR(100), id_proof_number VARCHAR(100),
    photo_path VARCHAR(255), id_image_path VARCHAR(255), document_path VARCHAR(255),
    qr_code_path VARCHAR(255), pre_registered TINYINT DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE blacklist (mobile VARCHAR(100), is_active TINYINT NOT NULL) ENGINE=InnoDB;
INSERT INTO blacklist VALUES('BLOCKED-DEMO', 1);
INSERT INTO pre_registrations (name,mobile,email,address,purpose,person_to_meet,department,visit_date,status) VALUES
    ('Fixture <today>','101','','','test','Desk','Demo',CURDATE(),'PENDING'),
    ('Fixture tomorrow','102','','','test','Desk','Demo',DATE_ADD(CURDATE(),INTERVAL 1 DAY),'PENDING'),
    ('Fixture past','103','','','test','Desk','Demo',DATE_SUB(CURDATE(),INTERVAL 1 DAY),'PENDING'),
    ('Legacy approval','104','','','test','Desk','Demo',CURDATE(),'APPROVED'),
    ('Blacklisted fixture','BLOCKED-DEMO','','','test','Desk','Demo',CURDATE(),'PENDING'),
    ('Concurrent fixture','106','','','test','Desk','Demo',CURDATE(),'PENDING');
INSERT INTO visitors (name,mobile,purpose,person_to_meet,department,in_time,status,photo_path) VALUES
  ('legacy fixture','999','ordinary','Desk','Demo',NOW(),'OUT','uploads/photos/fake-only.jpg'),
  ('  =2+3','+91 99999 00000',CONCAT(CHAR(9),'hidden'),'@DEMO','＋1',NOW(),'OUT',NULL);
"""

AUTH_FIXTURE = """<?php
require_once __DIR__ . '/../src/auth.php';
vms_start_session();
$role = $_GET['role'] ?? '';
if (!in_array($role, ['admin','office_admin','gate_admin','hod'], true)) exit('Bad fixture role.');
$_SESSION['role'] = $role;
$_SESSION['username'] = 'synthetic-' . $role;
$_SESSION['vms_authenticated'] = true;
echo vms_csrf_token();
"""

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

class Client:
    def __init__(self, base):
        self.base = base
        self.opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.csrf = ""
    def call(self, name, fields=None, files=None):
        headers = {}
        data = None
        if files is not None:
            marker = uuid.uuid4().hex
            pieces = []
            for key, value in (fields or {}).items():
                pieces.append((f'--{marker}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n').encode())
            for key, filename, mimetype, body in files:
                pieces.append((f'--{marker}\r\nContent-Disposition: form-data; name="{key}"; filename="{filename}"\r\nContent-Type: {mimetype}\r\n\r\n').encode() + body + b"\r\n")
            pieces.append(f"--{marker}--\r\n".encode())
            data = b"".join(pieces)
            headers["Content-Type"] = f"multipart/form-data; boundary={marker}"
        elif fields is not None:
            data = urllib.parse.urlencode(fields).encode()
        req = urllib.request.Request(self.base + name, data=data, headers=headers)
        try:
            with self.opener.open(req, timeout=15) as response:
                return response.status, response.read(), response.headers
        except urllib.error.HTTPError as response:
            return response.code, response.read(), response.headers
    def auth(self, role):
        code, body, _ = self.call("__fixture_auth.php?role=" + role)
        assert code == 200 and re.fullmatch(rb"[0-9a-f]{64}", body), (code, body)
        self.csrf = body.decode()
        return self
    def pre(self, action, id, token=None):
        return self.call("pre_reg_list.php", {"action": action, "id": id,
           "csrf_token": self.csrf if token is None else token})
    def save(self, files, token=None, **fields):
        values = dict(name="Synthetic Upload",purpose="Fixture",person_to_meet="Desk",
                      mobile="",email="",csrf_token=self.csrf if token is None else token)
        values.update(fields)
        return self.call("save_visitor.php", values, files)

def wait_until(fn, description):
    for _ in range(150):
        if fn():
            return
        time.sleep(0.1)
    raise RuntimeError("Timed out waiting for " + description)

def stop(proc):
    if proc and proc.poll() is None:
        os.killpg(proc.pid, signal.SIGTERM)
        try:
            proc.wait(5)
        except subprocess.TimeoutExpired:
            os.killpg(proc.pid, signal.SIGKILL)
            proc.wait()

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php", default="php")
    parser.add_argument("--php-ext-dir")
    parser.add_argument("--mariadbd", default="mariadbd")
    parser.add_argument("--install-db", default="mariadb-install-db")
    parser.add_argument("--client", default="mariadb")
    parser.add_argument("--basedir", default="/usr")
    args = parser.parse_args()
    count = 0
    def check(condition, description):
        nonlocal count
        assert condition, description
        count += 1
        print(f"PASS {description}", flush=True)

    with tempfile.TemporaryDirectory(prefix="vms-sec-fixture-") as temp:
        tmp = Path(temp)
        app = tmp / "app"
        for rel in FILES:
            dest = app / rel
            dest.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / rel, dest)
        config = app / "config"
        config.mkdir()
        (app / "public/__fixture_auth.php").write_text(AUTH_FIXTURE)
        db_socket = tmp / "db.sock"
        (config / "config.php").write_text(
            "<?php\nmysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);\n"
            "$conn=new mysqli('localhost','root','','vms_fixture',0," +
            "'" + str(db_socket) + "');\n$conn->set_charset('utf8mb4');\n")
        datadir = tmp / "db"
        subprocess.run([args.install_db, "--no-defaults", f"--basedir={args.basedir}",
                        f"--datadir={datadir}", "--auth-root-authentication-method=normal",
                        "--skip-test-db", "--skip-name-resolve"], check=True,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        db = server = None
        try:
            db = subprocess.Popen([args.mariadbd, "--no-defaults", f"--basedir={args.basedir}",
                f"--datadir={datadir}", f"--socket={db_socket}", "--skip-networking",
                f"--pid-file={tmp/'db.pid'}", f"--log-error={tmp/'db.log'}",
                "--innodb-buffer-pool-size=32M"], stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL, start_new_session=True)
            def sql(statement, use_db=True, ok=True):
                cmd = [args.client, "--no-defaults", "--protocol=socket", f"--socket={db_socket}",
                       "-uroot", "--batch", "--skip-column-names", "--raw"]
                if use_db:
                    cmd.append("vms_fixture")
                result = subprocess.run(cmd, input=statement, text=True, capture_output=True)
                if ok and result.returncode:
                    raise RuntimeError(result.stderr)
                return result.stdout.strip() if ok else result.returncode
            def ready():
                try:
                    return sql("SELECT 1", False) == "1"
                except RuntimeError:
                    return False
            wait_until(ready, "synthetic DB")
            sql(SCHEMA, False)
            sql((ROOT / "docs/visitor-security-migration.sql").read_text())
            check(sql("SELECT COUNT(*) FROM pre_registrations WHERE approved_at IS NOT NULL") == "0",
                  "migration never marks historical approvals as new")
            session_dir = tmp / "sessions"
            session_dir.mkdir()
            private_dir = tmp / "private-uploads"
            env = dict(os.environ, VMS_PRIVATE_UPLOAD_DIR=str(private_dir), PHP_CLI_SERVER_WORKERS="4")
            with socket.socket() as probe:
                probe.bind(("127.0.0.1", 0))
                port = probe.getsockname()[1]
            php = [args.php]
            if args.php_ext_dir:
                php += ["-n", "-d", "extension_dir=" + args.php_ext_dir,
                        "-d", "extension=mysqlnd", "-d", "extension=mysqli", "-d", "extension=fileinfo"]
            php += ["-d", "upload_max_filesize=8M", "-d", "post_max_size=22M",
                    "-d", "session.save_path=" + str(session_dir), "-d", "display_errors=0",
                    "-S", f"127.0.0.1:{port}", "-t", str(app / "public")]
            web_log = open(tmp / "web.log", "wb")
            server = subprocess.Popen(php, env=env, cwd=app / "public",
                                      stdout=web_log, stderr=web_log, start_new_session=True)
            base = f"http://127.0.0.1:{port}/"
            anonymous = Client(base)
            def web_ready():
                try: return anonymous.call("__fixture_auth.php?role=nope")[0] == 200
                except (OSError, urllib.error.URLError): return False
            wait_until(web_ready, "PHP server")
            admin = Client(base).auth("admin")
            office = Client(base).auth("office_admin")
            gate = Client(base).auth("gate_admin")
            hod = Client(base).auth("hod")
            check(anonymous.save([])[0] == 401, "anonymous upload rejected")
            check(office.save([])[0] == 403, "office role cannot upload")
            check(gate.save([], token="invalid")[0] == 403, "upload CSRF token required")
            check(gate.save([("photo","fake.png","image/png",b"<?php echo 'demo';")])[0] == 400,
                  "PHP payload disguised as image rejected")
            check(gate.save([("id_image","demo.html","image/png",b"<html>fixture</html>")])[0] == 400,
                  "HTML disguised as photo rejected")
            check(gate.save([("photo","large.png","image/png",PNG+b"x"*(5*1024*1024))])[0] == 400,
                  "oversized upload rejected before storage")
            check(gate.save([("photo","demo.png","image/png",PNG),
                             ("visitor_doc","invalid.pdf","application/pdf",b"<html>no</html>")])[0] == 400,
                  "later invalid file rejects entire request")
            check(private_dir.is_dir() and not list(private_dir.iterdir()), "failed upload leaves no orphaned files")
            before = int(sql("SELECT COUNT(*) FROM visitors"))
            check(gate.save([("photo","original.php","image/png",PNG),
                             ("id_image","original.png","image/png",PNG),
                             ("visitor_doc","permission.pdf","application/pdf",PDF)])[0] == 303,
                  "valid image and PDF files accepted by real multipart HTTP route")
            check(int(sql("SELECT COUNT(*) FROM visitors")) == before + 1, "visitor saved once")
            visitor = int(sql("SELECT MAX(id) FROM visitors"))
            tokens = sql(f"SELECT CONCAT_WS('|',photo_path,id_image_path,document_path) FROM visitors WHERE id={visitor}").split("|")
            check(len(tokens) == 3 and len(set(tokens)) == 3 and all(re.fullmatch(r"vms-private:[a-f0-9]{64}\.(?:png|pdf)", t) for t in tokens),
                  "random unique tokens with MIME-derived safe extensions")
            check(len(list(private_dir.iterdir())) == 3 and all(p.stat().st_mode & 0o777 == 0o600 for p in private_dir.iterdir()),
                  "three owner-only files written outside app root")
            check(private_dir.stat().st_mode & 0o777 == 0o700, "private directory owner-only")
            photo_url = f"download_visitor_file.php?id={visitor}&type=photo"
            for ty, expected in [("photo", PNG), ("id", PNG), ("document", PDF)]:
                code, body, headers = admin.call(f"download_visitor_file.php?id={visitor}&type={ty}")
                check(code == 200 and body == expected, "authorized " + ty + " download byte-for-byte")
                check(headers.get("Cache-Control") == "no-store" and headers.get("X-Content-Type-Options") == "nosniff" and "attachment" in headers.get("Content-Disposition", ""),
                      ty + " download is attachment-only, no-store and nosniff")
            check(anonymous.call(photo_url)[0] == 302, "anonymous download rejected")
            check(office.call(photo_url)[0] == 403 and hod.call(photo_url)[0] == 403, "non-download roles denied")
            check(gate.call(photo_url)[0] == 200, "gate admin can retrieve stored attachment")
            check(admin.call(f"download_visitor_file.php?id={visitor}&type=../../etc/passwd")[0] == 400, "unapproved file lookup rejected")
            check(admin.call("download_visitor_file.php?id=1&type=photo")[0] == 404, "legacy public file path not served")
            check(admin.call("download_visitor_file.php?id=999999&type=photo")[0] == 404, "missing visitor attachment not exposed")
            check(anonymous.call("uploads/" + tokens[0].split(":")[1])[0] == 404, "opaque attachment not served statically")
            check(b"download_visitor_file.php?id=" in admin.call("visitors_history.php")[1], "history links to authorized download route")
            check(b"download_visitor_file.php?id=" not in office.call("visitors_history.php")[1], "office history hides sensitive download links")
            start_count = int(sql("SELECT COUNT(*) FROM visitors"))
            check(anonymous.pre("approve",1)[0] == 401, "anonymous approval denied")
            check(hod.call("pre_reg_list.php")[0] == 403, "HOD workflow list denied")
            check(gate.pre("approve",1)[0] == 403, "gate admin cannot approve")
            check(office.pre("checkin",1)[0] == 403, "office admin cannot check in")
            check(admin.call("pre_reg_list.php?approve_id=1")[0] == 405, "legacy GET mutation denied")
            check(admin.pre("approve",1,"invalid")[0] == 403, "approval CSRF required")
            check(gate.pre("checkin",1)[0] == 409, "pending check-in denied")
            check(office.pre("approve",3)[0] == 409, "expired approval denied")
            check(office.pre("approve",9999)[0] == 404, "missing registration denied")
            check(gate.pre("checkin",4)[0] == 409, "legacy approved row cannot create second historical visit")
            code, page, _ = admin.call("pre_reg_list.php")
            check(code == 200 and b"Fixture &lt;today&gt;" in page and b"Fixture <today>" not in page,
                  "pre-registration list escapes untrusted text")
            check(office.pre("approve",1)[0] == 303, "office approval succeeds")
            check(int(sql("SELECT COUNT(*) FROM visitors")) == start_count, "approval alone creates no visit")
            check(office.pre("approve",1)[0] == 409, "repeat approval blocked")
            check(admin.pre("approve",2)[0] == 303, "future date can be approved")
            check(gate.pre("checkin",2)[0] == 409, "future visit cannot check in today")
            check(gate.pre("checkin",1,"invalid")[0] == 403, "arrival CSRF required")
            check(gate.pre("checkin",1)[0] == 303, "gate check-in succeeds on date")
            check(sql("SELECT COUNT(*) FROM visitors WHERE pre_registration_id=1 AND status='IN'") == "1",
                  "actual arrival is linked exactly once")
            check(gate.pre("checkin",1)[0] == 409, "repeat check-in blocked")
            check(office.pre("approve",5)[0] == 303 and gate.pre("checkin",5)[0] == 403, "blacklist checked at actual arrival")
            check(admin.pre("approve",6)[0] == 303, "concurrency fixture approved")
            with concurrent.futures.ThreadPoolExecutor(2) as pool:
                futures = [pool.submit(c.pre, "checkin", 6) for c in [gate, admin]]
                codes = sorted(f.result()[0] for f in futures)
            check(codes == [303, 409], "concurrent arrival requests yield one success and one conflict")
            check(sql("SELECT COUNT(*) FROM visitors WHERE pre_registration_id=6") == "1",
                  "concurrent requests create exactly one linked visit")
            check(sql("INSERT INTO visitors(pre_registration_id) VALUES(6)", ok=False) != 0,
                  "database uniqueness barrier rejects a duplicate link")
            code, report, _ = office.call("export_csv.php")
            rows = list(csv.DictReader(io.StringIO(report.decode(), newline="")))
            check(code == 200 and len(rows) >= start_count + 2, "authorized CSV report real HTTP route")
            row = next(r for r in rows if "=2+3" in r["Name"])
            check(row["Name"] == "'  =2+3", "leading whitespace formula escaped")
            check(row["Mobile"] == "'+91 99999 00000", "international mobile text preserved with apostrophe escape")
            check(row["Purpose"] == "'\thidden", "leading tab neutralized")
            check(row["Person to Meet"] == "'@DEMO", "at-sign trigger escaped")
            check(row["Department"] == "'＋1", "full-width operator escaped")
            check(any(r["Name"] == "legacy fixture" and r["Mobile"] == "999" and r["Purpose"] == "ordinary" for r in rows),
                  "ordinary report text and numeric mobile retained")
            check(gate.call("export_csv.php")[0] == 403, "CSV access remains restricted")
            print(f"{count} synthetic HTTP/database checks passed", flush=True)
        except Exception:
            for log in [tmp / "db.log", tmp / "web.log"]:
                if log.exists():
                    print(f"Synthetic fixture log ({log.name}):", log.read_text(errors="replace")[-4000:])
            raise
        finally:
            stop(server)
            stop(db)

if __name__ == "__main__":
    main()
