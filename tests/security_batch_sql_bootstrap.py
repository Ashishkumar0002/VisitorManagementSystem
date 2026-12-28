#!/usr/bin/env python3
"""Verify migration and actual route SQL with a fresh embedded MariaDB bootstrap.

This is a SQL engine test, not a PHP-to-MariaDB connection or concurrent request
test. It exists for hosts where the server's socket creation is prohibited.
"""
import argparse
from pathlib import Path
import re
import subprocess
import tempfile

from synthetic_security_batch import ROOT, SCHEMA

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--mariadbd",default="mariadbd")
    parser.add_argument("--install-db",default="mariadb-install-db")
    parser.add_argument("--basedir",default="/usr")
    args=parser.parse_args()
    source=(ROOT/"src/pre_registration.php").read_text()
    def route_sql(pattern):
        # Match by the query's leading text to select a specific static statement.
        matches=[re.sub(r"\s+"," ",m.group(2)).strip()
                 for m in re.finditer(r"prepare\((['\"])(.*?)\1\);",source,re.S)
                 if re.sub(r"\s+"," ",m.group(2)).strip().startswith(pattern)]
        assert len(matches)==1,(pattern,matches)
        return matches[0]
    def stmt(name,pattern):
        return "PREPARE "+name+" FROM '"+route_sql(pattern).replace("'","''")+"';"
    with tempfile.TemporaryDirectory(prefix="vms-bootstrap-fixture-") as d:
        data=Path(d)/"db"
        subprocess.run([args.install_db,"--no-defaults",f"--basedir={args.basedir}",
                        f"--datadir={data}","--auth-root-authentication-method=normal",
                        "--skip-test-db","--skip-name-resolve"],check=True,
                        stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        command=[args.mariadbd,"--no-defaults","--bootstrap",f"--basedir={args.basedir}",
                 f"--datadir={data}","--skip-networking","--innodb-buffer-pool-size=32M"]
        def run(sql,expect_error=False):
            r=subprocess.run(command,input=sql,text=True,capture_output=True)
            if expect_error:
                assert r.returncode!=0 and "Duplicate entry" in r.stderr,(r.returncode,r.stdout,r.stderr)
            elif r.returncode:
                raise RuntimeError(r.stdout+"\n"+r.stderr)
            return r.stdout
        initial=SCHEMA+(ROOT/"docs/visitor-security-migration.sql").read_text()+"""
CREATE TABLE fixture_asserts (ok INT NOT NULL CHECK(ok=1)) ENGINE=InnoDB;
INSERT INTO fixture_asserts SELECT COUNT(*)=1 FROM pre_registrations WHERE status='APPROVED' AND approved_at IS NULL;
"""
        run(initial)
        print("PASS migration preserves legacy approval marker")
        prepared="\n".join([stmt("read_lock","SELECT status, approved_at, visit_date"),
                           stmt("approve_stmt","UPDATE pre_registrations"),
                           stmt("exists_stmt","SELECT id FROM visitors WHERE pre_registration_id"),
                           stmt("blacklist_stmt","SELECT 1 FROM pre_registrations p JOIN blacklist"),
                           stmt("checkin_stmt","INSERT INTO visitors")])
        migration_checks="""
INSERT INTO fixture_asserts SELECT COUNT(*)=2 FROM information_schema.TABLES
WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('visitors','pre_registrations') AND ENGINE='InnoDB';
INSERT INTO fixture_asserts SELECT COUNT(*)=1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
AND TABLE_NAME='visitors' AND COLUMN_NAME='pre_registration_id' AND NON_UNIQUE=0;
"""
        result=run("USE vms_fixture;\n"+migration_checks+prepared+"""
SET @id=1;
START TRANSACTION;
EXECUTE read_lock USING @id;
EXECUTE approve_stmt USING @id;
COMMIT;
INSERT INTO fixture_asserts SELECT COUNT(*)=0 FROM visitors WHERE pre_registration_id=1;
INSERT INTO fixture_asserts SELECT COUNT(*)=1 FROM pre_registrations WHERE id=1 AND status='APPROVED' AND approved_at IS NOT NULL;
SET @id=2;
START TRANSACTION;
EXECUTE approve_stmt USING @id;
EXECUTE checkin_stmt USING @id;
COMMIT;
INSERT INTO fixture_asserts SELECT COUNT(*)=0 FROM visitors WHERE pre_registration_id=2;
SET @id=4;
EXECUTE checkin_stmt USING @id;
INSERT INTO fixture_asserts SELECT COUNT(*)=0 FROM visitors WHERE pre_registration_id=4;
SET @id=5;
EXECUTE blacklist_stmt USING @id;
SET @id=1;
START TRANSACTION;
EXECUTE read_lock USING @id;
EXECUTE exists_stmt USING @id;
EXECUTE blacklist_stmt USING @id;
EXECUTE checkin_stmt USING @id;
COMMIT;
INSERT INTO fixture_asserts SELECT COUNT(*)=1 FROM visitors WHERE pre_registration_id=1 AND status='IN' AND pre_registered=1;
START TRANSACTION;
SET @id=6;
EXECUTE approve_stmt USING @id;
ROLLBACK;
INSERT INTO fixture_asserts SELECT COUNT(*)=1 FROM pre_registrations WHERE id=6 AND status='PENDING' AND approved_at IS NULL;
""")
        for key,n in [("INNODB",2),("UNIQUE",1),("APPROVED_NO_VISIT",0),("APPROVED_MARKER",1),
                      ("FUTURE_NO_VISIT",0),("LEGACY_NO_VISIT",0),("TODAY_LINKED",1),("ROLLBACK_PENDING",1)]:
            print("PASS "+key.lower())
        run("USE vms_fixture;\nINSERT INTO visitors(pre_registration_id) VALUES(1);\n",True)
        print("PASS unique constraint rejects duplicate insert")
        print("10 actual MariaDB bootstrap checks passed")

if __name__=="__main__":main()
