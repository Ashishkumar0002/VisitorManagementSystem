#!/usr/bin/env python3
"""Run synthetic QR-pass CGI tests (PHP 8+, GD, zxing-cpp and Pillow).
Install decoder dependencies in an isolated environment:
  python -m pip install zxing-cpp==3.2.3 pillow==13.0.0
No production configuration, database, credentials, mail, or network is used.
"""
import argparse
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import urllib.parse
from PIL import Image
import zxingcpp

ROOT = Path(__file__).resolve().parents[1]
FIXTURE_DB = """<?php
class Result {
    function __construct(private $row) {}
    function fetch_assoc() { return $this->row; }
}
class FixtureConn {
    public $rows;
    function __construct(private $path) {
        $this->rows = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }
    function prepare($sql) { return new FixtureStmt($this, $sql); }
    function save() { file_put_contents($this->path, json_encode($this->rows, JSON_THROW_ON_ERROR)); }
}
class FixtureStmt {
    public $affected_rows = 0;
    private $params = [];
    private $result;
    function __construct(private $conn, private $sql) {}
    function bind_param($types, &...$args) { $this->params = $args; return true; }
    function execute() {
        $a = $this->params;
        if ($this->sql === 'SELECT qr_code_path FROM visitors WHERE id = ? LIMIT 1') {
            $this->result = new Result(isset($this->conn->rows[$a[0]]) ? ['qr_code_path' => $this->conn->rows[$a[0]]] : null);
        } elseif ($this->sql === "UPDATE visitors SET qr_code_path = ? WHERE id = ? AND (qr_code_path IS NULL OR qr_code_path = '')") {
            if (array_key_exists($a[1], $this->conn->rows) && !$this->conn->rows[$a[1]]) {
                $this->conn->rows[$a[1]] = $a[0]; $this->conn->save(); $this->affected_rows = 1;
            }
        } else throw new RuntimeException('Unexpected fixture query');
        return true;
    }
    function get_result() { return $this->result; }
    function close() {}
}
$conn = new FixtureConn(getenv('VMS_QR_FIXTURE_STATE'));
"""
AUTH = """<?php
require_once __DIR__ . '/../src/auth.php';
vms_start_session();
$role = $_GET['role'] ?? '';
$_SESSION['role'] = $role;
$_SESSION['username'] = 'synthetic';
$_SESSION['vms_authenticated'] = true;
echo vms_csrf_token();
"""
MARKUP = """<?php
require_once __DIR__ . '/../src/qr_pass.php';
echo vms_qr_pass_markup(['id'=>1,'qr_code_path'=>'VMS-1-20270101']);
echo vms_qr_pass_markup(['id'=>2,'qr_code_path'=>"<script>alert(1)</script>"]);
"""

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php-cgi', default='php-cgi')
    parser.add_argument('--php-ext-dir')
    args = parser.parse_args()
    count = 0
    def check(ok, message):
        nonlocal count
        assert ok, message
        count += 1
        print('PASS', message)

    with tempfile.TemporaryDirectory(prefix='vms-qr-fixture-') as d:
        root = Path(d)
        for name in ('public','src','config','sessions','phpqrcode'):
            (root/name).mkdir()
        for name in ('src/auth.php','src/qr_pass.php','public/generate_qr.php','public/visitor_qr_image.php'):
            shutil.copyfile(ROOT/name, root/name)
        # Copy only the encoder source files. No vendor demo route or cache.
        for name in ('qrlib.php','qrconst.php','qrconfig.php','qrtools.php','qrspec.php','qrimage.php',
                     'qrinput.php','qrbitstream.php','qrsplit.php','qrrscode.php','qrmask.php','qrencode.php'):
            shutil.copyfile(ROOT/'phpqrcode'/name, root/'phpqrcode'/name)
        (root/'config/config.php').write_text(FIXTURE_DB)
        (root/'public/auth_fixture.php').write_text(AUTH)
        (root/'public/markup_fixture.php').write_text(MARKUP)
        state = root/'state.json'
        state.write_text(json.dumps({'1':None,'2':'<script>alert(1)</script>','3':'VMS-99-20270101'}))
        class Client:
            def __init__(self): self.cookie='';self.csrf=''
            def call(self, route, fields=None, disable_gd=False):
                path,_,query=route.partition('?')
                body=urllib.parse.urlencode(fields or {}).encode()
                cmd=[args.php_cgi,'-n']
                if args.php_ext_dir: cmd += ['-d','extension_dir='+args.php_ext_dir]
                if not disable_gd: cmd += ['-d','extension=gd']
                cmd += ['-d','cgi.force_redirect=0','-d','session.save_path='+str(root/'sessions'),'-d','display_errors=stderr']
                env=dict(os.environ, REQUEST_METHOD='GET' if fields is None else 'POST',
                    SCRIPT_FILENAME=str(root/'public'/path), SCRIPT_NAME='/'+path, DOCUMENT_ROOT=str(root/'public'),
                    QUERY_STRING=query, CONTENT_TYPE='application/x-www-form-urlencoded', CONTENT_LENGTH=str(len(body)),
                    SERVER_PROTOCOL='HTTP/1.1', GATEWAY_INTERFACE='CGI/1.1', HTTP_COOKIE=self.cookie,
                    REDIRECT_STATUS='200', VMS_QR_FIXTURE_STATE=str(state))
                r=subprocess.run(cmd,env=env,cwd=root/'public',input=body,capture_output=True,check=True)
                headers,sep,data=r.stdout.partition(b'\r\n\r\n')
                assert sep and not r.stderr, (headers,r.stderr)
                headers=dict(line.decode().split(': ',1) for line in headers.splitlines() if b': ' in line)
                headers={k.lower():v for k,v in headers.items()}
                if 'set-cookie' in headers: self.cookie=headers['set-cookie'].split(';')[0]
                return int(headers.get('status','200').split()[0]),data,headers
            def login(self,role):
                code,data,_=self.call('auth_fixture.php?role='+role)
                assert code==200
                self.csrf=data.decode()
                return self
        anon=Client()
        check(anon.call('visitor_qr_image.php?id=1')[0]==302,'anonymous request redirects to login')
        gate=Client().login('gate_admin')
        check(gate.call('generate_qr.php',{'id':'1','csrf_token':'bad'})[0]==403,'generation requires CSRF')
        check(gate.call('visitor_qr_image.php?id=1')[0]==404,'unrecorded pass unavailable')
        check(gate.call('generate_qr.php',{'id':'1','csrf_token':gate.csrf})[0]==303,'authorized generation accepted')
        token=json.loads(state.read_text())['1']
        check(token.startswith('VMS-1-') and len(token)==14,'database stores generated text identifier')
        check(gate.call('generate_qr.php',{'id':'1','csrf_token':gate.csrf})[0]==409,'repeat generation cannot overwrite')
        check(Client().login('office_admin').call('generate_qr.php',{'id':'1','csrf_token':'bad'})[0]==403,'non-generator role denied')
        for role in ('admin','office_admin','gate_admin','hod'):
            code,data,headers=Client().login(role).call('visitor_qr_image.php?id=1')
            check(code==200 and data[:8]==b'\x89PNG\r\n\x1a\n' and headers.get('content-type')=='image/png',role+' sees PNG')
            check(headers.get('cache-control')=='no-store' and headers.get('x-content-type-options')=='nosniff',role+' response is private')
            decoded=zxingcpp.read_barcode(Image.open(io.BytesIO(data)))
            check(decoded is not None and decoded.text==token,role+' QR decodes to exact text identifier')
        check(gate.call('visitor_qr_image.php?id=1',{})[0]==405,'only GET accepted')
        check(gate.call('visitor_qr_image.php?id=0')[0]==400,'invalid ID rejected')
        check(gate.call('visitor_qr_image.php?id[]=1')[0]==400,'array ID rejected')
        check(gate.call('visitor_qr_image.php?id=2')[0]==404,'malicious legacy value not encoded')
        check(gate.call('visitor_qr_image.php?id=3')[0]==404,'wrong visitor ID token rejected')
        check(gate.call('visitor_qr_image.php?id=4')[0]==404,'missing visitor rejected')
        check(gate.call('visitor_qr_image.php?id=1',disable_gd=True)[0]==503,'missing GD handled without data loss')
        data=gate.call('markup_fixture.php')[1]
        check(b'src="visitor_qr_image.php?id=1"' in data and b'VMS-1-20270101' in data,'safe same-origin image and text')
        check(b'&lt;script&gt;' in data and b'<script>' not in data,'legacy value escaped and never used as URL')
        check(not (root/'phpqrcode/cache').exists(),'QR generation creates no cache files')
    print(f'{count} QR pass regression checks passed.')

if __name__=='__main__': main()
