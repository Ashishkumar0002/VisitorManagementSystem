#!/usr/bin/env python3
"""Actual PHP-CGI request tests, with synthetic fixture SQL adapter only.

Use this when the test host cannot open a listening socket. Run the separate
synthetic_security_batch.py with real MariaDB on a normal isolated test host
before approving production rollout. No production config or data is read.
"""
import argparse
import base64
import csv
import datetime as dt
import io
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import urllib.parse
import uuid

from synthetic_security_batch import ROOT, FILES, PNG, PDF, AUTH_FIXTURE

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--php-cgi",default="php-cgi")
    parser.add_argument("--php-ext-dir")
    args=parser.parse_args()
    count=0
    def check(ok, name):
        nonlocal count
        assert ok, name
        count+=1
        print("PASS "+name,flush=True)
    with tempfile.TemporaryDirectory(prefix="vms-cgi-fixture-") as d:
        root=Path(d); app=root/"app"; public=app/"public"; storage=root/"private"
        for rel in FILES:
            dest=app/rel; dest.parent.mkdir(parents=True,exist_ok=True)
            shutil.copyfile(ROOT/rel,dest)
        shutil.copyfile(ROOT/"tests/security_batch_fixture_db.php",root/"fixture_db.php")
        (app/"config").mkdir()
        (app/"config/config.php").write_text("<?php require '"+str(root/"fixture_db.php")+"'; $conn=new FixtureConn(getenv('VMS_FIXTURE_STATE'));")
        (public/"__fixture_auth.php").write_text(AUTH_FIXTURE)
        sessions=root/"sessions"; sessions.mkdir()
        state=root/"state.json"
        today=dt.date.today()
        def pre(name, day, mobile="100", status="PENDING"):
            return dict(name=name,visit_date=str(day),mobile=mobile,email="",address="",purpose="Fixture",
                        person_to_meet="Desk",department="Demo",status=status,approved_at=None)
        def vis(id,name,mobile,purpose,person,dept,photo=None):
            return dict(id=id,name=name,mobile=mobile,purpose=purpose,person_to_meet=person,
                        department=dept,in_time=str(today),out_time=None,status="OUT",photo_path=photo,
                        id_image_path=None,document_path=None,qr_code_path=None,pre_registration_id=None)
        state.write_text(json.dumps(dict(today=str(today),blacklist=["BLOCKED"],pre={
            1:pre("Fixture <today>",today),2:pre("Tomorrow",today+dt.timedelta(days=1)),
            3:pre("Past",today-dt.timedelta(days=1)),4:pre("Legacy",today,status="APPROVED"),
            5:pre("Blocked",today,"BLOCKED"),6:pre("Second arrival",today)},
            visitors={1:vis(1,"legacy fixture","999","ordinary","Desk","Demo","uploads/photos/fake-only.jpg"),
                      2:vis(2,"  =2+3","+91 99999 00000","\thidden","@DEMO","＋1")})))
        def current():return json.loads(state.read_text())
        class CGI:
            def __init__(self):self.cookie="";self.csrf=""
            def call(self,relative,fields=None,files=None):
                path,_,qs=relative.partition("?")
                if files is not None:
                    b=uuid.uuid4().hex; parts=[]
                    for k,v in (fields or {}).items():parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
                    for k,filename,mime,content in files:
                        parts.append(f'--{b}\r\nContent-Disposition: form-data; name="{k}"; filename="{filename}"\r\nContent-Type: {mime}\r\n\r\n'.encode()+content+b"\r\n")
                    body=b"".join(parts)+f"--{b}--\r\n".encode()
                    content_type="multipart/form-data; boundary="+b
                else:
                    body=urllib.parse.urlencode(fields or {}).encode()
                    content_type="application/x-www-form-urlencoded"
                cmd=[args.php_cgi,"-n"]
                if args.php_ext_dir:cmd+=["-d","extension_dir="+args.php_ext_dir]
                cmd+=["-d","extension=fileinfo","-d","cgi.force_redirect=0",
                      "-d","session.save_path="+str(sessions),"-d","upload_max_filesize=8M","-d","post_max_size=22M",
                      "-d","display_errors=stderr"]
                env=dict(os.environ,REQUEST_METHOD="POST" if fields is not None or files is not None else "GET",
                         SCRIPT_FILENAME=str(public/path),SCRIPT_NAME="/"+path,DOCUMENT_ROOT=str(public),
                         QUERY_STRING=qs,CONTENT_TYPE=content_type,CONTENT_LENGTH=str(len(body)),
                         SERVER_PROTOCOL="HTTP/1.1",GATEWAY_INTERFACE="CGI/1.1",HTTP_COOKIE=self.cookie,
                         REDIRECT_STATUS="200",VMS_PRIVATE_UPLOAD_DIR=str(storage),VMS_FIXTURE_STATE=str(state))
                r=subprocess.run(cmd,env=env,cwd=public,input=body,capture_output=True)
                if r.returncode:raise RuntimeError(r.stderr.decode(errors="replace"))
                h,sep,data=r.stdout.partition(b"\r\n\r\n")
                if not sep:raise RuntimeError(r.stdout[:500])
                headers=dict(line.decode().split(": ",1) for line in h.splitlines() if b": " in line)
                if "Set-Cookie" in headers:self.cookie=headers["Set-Cookie"].split(";")[0]
                code=int(headers.get("Status","200").split()[0])
                return code,data,headers
            def login(self,role):
                code,data,_=self.call("__fixture_auth.php?role="+role)
                assert code==200 and re.fullmatch(rb"[0-9a-f]{64}",data),(code,data)
                self.csrf=data.decode();return self
            def save(self,files,csrf=None):
                return self.call("save_visitor.php",dict(name="Synthetic upload",mobile="",email="",purpose="Fixture",
                    person_to_meet="Desk",csrf_token=self.csrf if csrf is None else csrf),files)
            def pre(self,action,id,csrf=None):
                return self.call("pre_reg_list.php",dict(action=action,id=id,csrf_token=self.csrf if csrf is None else csrf))
        anon=CGI();admin=CGI().login("admin");gate=CGI().login("gate_admin");office=CGI().login("office_admin");hod=CGI().login("hod")
        check(anon.save([])[0]==401,"anonymous upload blocked")
        check(office.save([])[0]==403,"office upload blocked")
        check(gate.save([],csrf="BAD")[0]==403,"upload CSRF required")
        check(gate.save([("photo","fake.png","image/png",b"<?php echo 1;")])[0]==400,"PHP payload in image blocked")
        check(gate.save([("id_image","test.png","image/png",b"<html>bad</html>")])[0]==400,"HTML payload in image blocked")
        check(gate.save([("photo","large.png","image/png",PNG+b"x"*(5*1024*1024))])[0]==400,"size bound enforced")
        check(gate.save([("photo","test.png","image/png",PNG),("visitor_doc","fake.pdf","application/pdf",b"HTML")])[0]==400,"invalid later file aborts upload")
        check(storage.is_dir() and not list(storage.iterdir()),"no orphan after invalid later file")
        check(gate.save([("photo","original.php","image/png",PNG),("id_image","same.png","image/png",PNG),
                         ("visitor_doc","dummy.pdf","application/pdf",PDF)])[0]==303,"valid multipart uploaded")
        row=current()["visitors"]["3"]; tokens=[row[k] for k in ["photo_path","id_image_path","document_path"]]
        check(len(set(tokens))==3 and all(re.fullmatch(r"vms-private:[a-f0-9]{64}\.(png|pdf)",x) for x in tokens),"opaque random safe names")
        check(len(list(storage.iterdir()))==3 and all(p.stat().st_mode&0o777==0o600 for p in storage.iterdir()),"private file perms")
        check(storage.stat().st_mode&0o777==0o700,"private directory perms")
        for ty,expected in [("photo",PNG),("id",PNG),("document",PDF)]:
            code,data,h=admin.call(f"download_visitor_file.php?id=3&type={ty}")
            check(code==200 and data==expected,"download bytes match "+ty)
            check(h.get("Cache-Control")=="no-store" and h.get("X-Content-Type-Options")=="nosniff" and "attachment" in h.get("Content-Disposition",""),"attachment-only "+ty)
        url="download_visitor_file.php?id=3&type=photo"
        check(anon.call(url)[0]==302,"anonymous download blocked")
        check(office.call(url)[0]==403 and hod.call(url)[0]==403,"non-file roles blocked")
        check(gate.call(url)[0]==200,"gate file permission")
        check(admin.call("download_visitor_file.php?id=3&type=../../etc/passwd")[0]==400,"allowlisted retrieval types")
        check(admin.call("download_visitor_file.php?id=1&type=photo")[0]==404,"legacy path not served")
        check(admin.call("download_visitor_file.php?id=9999&type=photo")[0]==404,"missing visitor not served")
        check(b"download_visitor_file.php?id=" in admin.call("visitors_history.php")[1] and b"download_visitor_file.php?id=" not in office.call("visitors_history.php")[1],"history links role-scoped")
        initial=len(current()["visitors"])
        check(anon.pre("approve",1)[0]==401,"anonymous approval blocked")
        check(hod.call("pre_reg_list.php")[0]==403,"HOD list blocked")
        check(gate.pre("approve",1)[0]==403,"gate approval blocked")
        check(office.pre("checkin",1)[0]==403,"office check-in blocked")
        check(admin.call("pre_reg_list.php?approve_id=1")[0]==405,"GET mutation blocked")
        check(admin.pre("approve",1,"BAD")[0]==403,"approval CSRF required")
        check(gate.pre("checkin",1)[0]==409,"pending check-in blocked")
        check(office.pre("approve",3)[0]==409,"past approval blocked")
        check(office.pre("approve",999)[0]==404,"missing registration blocked")
        check(gate.pre("checkin",4)[0]==409,"legacy approval reconciliation required")
        code,data,_=admin.call("pre_reg_list.php")
        check(code==200 and b"Fixture &lt;today&gt;" in data and b"Fixture <today>" not in data,"list output escaped")
        check(office.pre("approve",1)[0]==303,"approval action succeeds")
        check(len(current()["visitors"])==initial,"approval makes no visit")
        check(office.pre("approve",1)[0]==409,"repeat approval blocked")
        check(admin.pre("approve",2)[0]==303 and gate.pre("checkin",2)[0]==409,"future date approval not check-in")
        check(gate.pre("checkin",1,"BAD")[0]==403,"check-in CSRF required")
        check(gate.pre("checkin",1)[0]==303,"arrival check-in succeeds")
        check(sum(x["pre_registration_id"]==1 for x in current()["visitors"].values())==1,"visit linked")
        check(gate.pre("checkin",1)[0]==409,"duplicate arrival blocked")
        check(admin.pre("approve",5)[0]==303 and gate.pre("checkin",5)[0]==403,"blacklist blocked at arrival")
        check(admin.pre("approve",6)[0]==303 and admin.pre("checkin",6)[0]==303,"separate second visit allowed")
        code,data,_=office.call("export_csv.php")
        rows=list(csv.DictReader(io.StringIO(data.decode(),newline="")))
        check(code==200 and len(rows)==initial+2,"real CSV route serialized fixture rows")
        row=next(r for r in rows if "=2+3" in r["Name"])
        check(row["Name"]=="'  =2+3","formula hidden by whitespace escaped")
        check(row["Mobile"]=="'+91 99999 00000","international mobile kept as literal")
        check(row["Purpose"]=="'\thidden","tab prefix escaped")
        check(row["Person to Meet"]=="'@DEMO","at-sign escaped")
        check(row["Department"]=="'＋1","full-width operator escaped")
        check(any(r["Name"]=="legacy fixture" and r["Mobile"]=="999" and r["Purpose"]=="ordinary" for r in rows),"ordinary CSV cells unchanged")
        check(gate.call("export_csv.php")[0]==403,"CSV permissions intact")
        print(f"{count} direct CGI checks passed (synthetic adapter, not live MySQL)",flush=True)
if __name__=="__main__":main()
