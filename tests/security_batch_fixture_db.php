<?php
// Fixture-only SQL adapter for direct CGI testing on hosts that prohibit sockets.
// Do not load this file in the application; actual database integration is separate.
function vms_fixture_sql($sql) { return preg_replace('/\s+/', ' ', trim($sql)); }
class FixtureResult {
    private $rows; private $i=0; public $num_rows;
    function __construct($rows) { $this->rows=array_values($rows); $this->num_rows=count($rows); }
    function fetch_assoc() { return $this->rows[$this->i++] ?? null; }
}
class FixtureConn {
    public $state; private $tx=null; private $file;
    function __construct($file) {
        $this->file=$file; $this->state=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        register_shutdown_function(function() {
            if ($this->tx === null) file_put_contents($this->file,json_encode($this->state,JSON_THROW_ON_ERROR));
        });
    }
    function begin_transaction() { $this->tx=$this->state; return true; }
    function rollback() { $this->state=$this->tx; $this->tx=null; return true; }
    function commit() { $this->tx=null; return true; }
    function prepare($sql) { return new FixtureStmt($this,vms_fixture_sql($sql)); }
    function query($sql) {
        $sql=vms_fixture_sql($sql);
        if (str_contains($sql,"information_schema.TABLES")) return new FixtureResult([['total'=>2]]);
        if (str_contains($sql,"information_schema.STATISTICS")) return new FixtureResult([['INDEX_NAME'=>'unique']]);
        if (str_starts_with($sql,'SELECT p.id, p.name, p.mobile, p.purpose, p.visit_date,')) {
            $rows=[];
            foreach($this->state['pre'] as $id=>$row) {
                if ($this->visitFor($id)) continue;
                $rows[]=$row+['id'=>$id,'visitor_id'=>null,'today'=>$this->state['today']];
            }
            return new FixtureResult($rows);
        }
        if ($sql==='SELECT * FROM visitors WHERE 1=1 ORDER BY in_time DESC') return new FixtureResult($this->state['visitors']);
        throw new RuntimeException('Unexpected fixture query: '.$sql);
    }
    function visitFor($id) {
        foreach($this->state['visitors'] as $row) if (($row['pre_registration_id']??null)===$id) return $row;
        return null;
    }
    function newVisit($row) {
        $id=count($this->state['visitors'])+1;
        $this->state['visitors'][$id]=$row+['id'=>$id,'out_time'=>null,'qr_code_path'=>null,'photo_path'=>null,
            'id_image_path'=>null,'document_path'=>null,'pre_registration_id'=>null,'in_time'=>$this->state['today'].' 10:00:00','status'=>'IN'];
    }
}
class FixtureStmt {
    private $conn; private $sql; private $params=[]; private $result;
    public $affected_rows=0;
    function __construct($conn,$sql) { $this->conn=$conn;$this->sql=$sql; }
    function bind_param($types,&...$args) {$this->params=$args;return true;}
    function execute() {
        $sql=$this->sql;$a=$this->params;$s=&$this->conn->state;$this->result=new FixtureResult([]);
        if ($sql==="SELECT 1 FROM blacklist WHERE mobile = ? AND is_active = 1 LIMIT 1") {
            if(in_array($a[0],$s['blacklist'],true))$this->result=new FixtureResult([['1'=>1]]);
        } elseif(str_starts_with($sql,'INSERT INTO visitors (name, mobile, email, address, id_proof_type,')) {
            $keys=['name','mobile','email','address','id_proof_type','id_proof_number','purpose','person_to_meet','department','photo_path','id_image_path','document_path'];
            $this->conn->newVisit(array_combine($keys,$a));$this->affected_rows=1;
        } elseif(str_starts_with($sql,'SELECT status, approved_at, visit_date, CURDATE() AS today')) {
            if(isset($s['pre'][$a[0]]))$this->result=new FixtureResult([$s['pre'][$a[0]]+['today'=>$s['today']]]);
        } elseif(str_starts_with($sql,"UPDATE pre_registrations SET status='APPROVED', approved_at=NOW()")) {
            if(isset($s['pre'][$a[0]])&&$s['pre'][$a[0]]['status']==='PENDING'&&$s['pre'][$a[0]]['approved_at']===null) {
                $s['pre'][$a[0]]['status']='APPROVED';$s['pre'][$a[0]]['approved_at']=$s['today'].' 09:00:00';$this->affected_rows=1;
            }
        } elseif($sql==='SELECT id FROM visitors WHERE pre_registration_id = ? LIMIT 1'){
            if($row=$this->conn->visitFor($a[0]))$this->result=new FixtureResult([['id'=>$row['id']]]);
        } elseif(str_starts_with($sql,'SELECT 1 FROM pre_registrations p JOIN blacklist')){
            if(isset($s['pre'][$a[0]])&&in_array($s['pre'][$a[0]]['mobile'],$s['blacklist'],true))$this->result=new FixtureResult([['1'=>1]]);
        } elseif(str_starts_with($sql,'INSERT INTO visitors (name, mobile, email, address, purpose, person_to_meet, department,')){
            $row=$s['pre'][$a[0]]??null;
            if($row&&$row['status']==='APPROVED'&&$row['approved_at']&&$row['visit_date']===$s['today']&&!$this->conn->visitFor($a[0])){
                $this->conn->newVisit($row+['pre_registration_id'=>$a[0]]); // visit status is overridden below
                $id=count($s['visitors']);$s['visitors'][$id]['status']='IN';$s['visitors'][$id]['id']=$id;
                $this->affected_rows=1;
            }
        } elseif(preg_match('/^SELECT (photo_path|id_image_path|document_path) AS storage_token FROM visitors WHERE id = \? LIMIT 1$/',$sql,$m)){
            if(isset($s['visitors'][$a[0]]))$this->result=new FixtureResult([['storage_token'=>$s['visitors'][$a[0]][$m[1]]]]);
        } elseif($sql==='SELECT id, name, mobile, purpose, person_to_meet, department, in_time, out_time, status FROM visitors WHERE 1=1 ORDER BY in_time DESC') {
            $this->result=new FixtureResult($s['visitors']);
        } else {throw new RuntimeException('Unexpected fixture statement: '.$sql);}
        return true;
    }
    function get_result() {return $this->result;}
    function close() {}
}
function mysqli_query($c,$sql){return $c->query($sql);}
function mysqli_fetch_assoc($r){return $r->fetch_assoc();}
function mysqli_num_rows($r){return $r->num_rows;}
function mysqli_real_escape_string($c,$s){return addslashes($s);}
