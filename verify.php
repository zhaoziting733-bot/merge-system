<?php
// Regression fixture for mybb/merge-system #272. Run from a separate checkout:
// php -n verify.php /path/to/merge-system
// CHECK_CYCLES=1 php -n verify.php /path/to/patched/merge-system
// Requires PHP 8 with mbstring, exec and sqlite3 CLI with JSON output.
// Run the cycle cases on the patched version only. The old importer recurses.
// SQLite substitutes for the MySQL drivers. The data and schema are synthetic.
// UI, parser, group mapping, IP fields and key generation are stubbed out.
if (PHP_SAPI !== 'cli' || $argc !== 2 || !is_file($argv[1].'/resources/functions.php')) exit(2);
chdir($argv[1]);
define('IN_MYBB',1);
define('TIME_NOW',1750000000);
define('TABLE_PREFIX','m_');
define('OLD_TABLE_PREFIX','gdn_');
date_default_timezone_set('UTC');
$warnings = array();
set_error_handler(function($level,$message,$file,$line) use (&$warnings) {
    if ($level === E_DEPRECATED) return true;
    $warnings[basename($file).':'.$line.' '.$message] = true;
    return true;
});
require 'resources/constants.php';
require 'resources/functions.php';
require 'resources/class_converter_module.php';
require 'resources/class_cache_handler.php';
foreach (array('forums','users','threads','posts') as $table) {
    require "resources/modules/$table.php";
    require "boards/vanilla/$table.php";
}
function my_strtolower($s){return mb_strtolower($s);}
function my_substr($s,$i,$n){return mb_substr($s,$i,$n);}
function my_inet_pton($s){return '';}
function generate_loginkey(){return '';}
class Stub {
    function set_column_warning_in_progress(...$args){global $warnings; $warnings['column '.$args[1].'.'.$args[2]]=true;}
    function sprintf(...$args){return '';}
    function __get($k){return '';}
    function print_progress(...$args){}
    function datatrace(...$args){}
    function convert($s){return $s;}
    function convert_title($s){return $s;}
    function get_gid($id){return 2;}
    function get_group_id($ids,$remove){return '';}
}
class LocalDB {
    public $name, $prefix, $id, $changed, $type='sqlite';
    function __construct($name,$prefix) { $this->name=$name; $this->prefix=$prefix; }
    function run($sql) {
        $cmd='sqlite3 -batch -bail -json '.escapeshellarg($this->name).' '.escapeshellarg($sql).' 2>&1';
        exec($cmd,$out,$code);
        if ($code) throw new Exception(implode("\n",$out)."\n".$sql);
        return $out ? json_decode(implode("\n",$out),true,512,JSON_THROW_ON_ERROR) : [];
    }
    function query($sql){return new ArrayIterator($this->run($sql));}
    function simple_select($table,$fields='*',$where='',$opts=[]) {
        $sql="SELECT $fields FROM ".$this->prefix.$table;
        if ($where!=='') $sql.=" WHERE $where";
        if(isset($opts['order_by'])) $sql.=' ORDER BY '.$opts['order_by'].' '.($opts['order_dir']??'');
        if(isset($opts['limit'])) $sql.=' LIMIT '.$opts['limit'].' OFFSET '.($opts['limit_start']??0);
        return $this->query($sql);
    }
    function fetch_array($it) { if (!$it->valid()) return false; $r=$it->current(); $it->next(); return $r; }
    function fetch_field($it,$key){return $it->current()[$key]??false;}
    function free_result($it){}
    function insert_query($table,$fields) {
        $s="INSERT INTO ".$this->prefix.$table." (\"".implode('","',array_keys($fields))."\") VALUES ('".implode("','",$fields)."'); SELECT last_insert_rowid() AS id";
        return $this->id=$this->run($s)[0]['id'];
    }
    function update_query($table,$fields,$where,$limit=null) {
        $values=[]; foreach($fields as $field=>$value) $values[]="$field='$value'";
        $s='UPDATE '.$this->prefix.$table.' SET '.implode(',',$values).' WHERE '.$where.'; SELECT changes() AS n';
        return $this->changed=$this->run($s)[0]['n'];
    }
    function affected_rows(){return $this->changed;}
    function num_rows($it){return count($it);}
    function insert_id(){return $this->id;}
    function replace_query($table,$fields){}
    function escape_string($s){return str_replace("'","''",(string)$s);}
    function escape_binary($s){return $s;}
}
$path=tempnam(sys_get_temp_dir(),'vanillatest');
register_shutdown_function(function()use($path){if(is_file($path))unlink($path);});
$db=new LocalDB($path,TABLE_PREFIX);
$source=new LocalDB($path,OLD_TABLE_PREFIX);
$import_session=['encode_to_utf8'=>0,'board'=>'vanilla'];
$stub=$output=$lang=new Stub;
$mods=[];
foreach (['users'=>'uid','forums'=>'fid','threads'=>'tid','posts'=>'pid'] as $table=>$pk) {
    $m=$mods[$table]=(new ReflectionClass('VANILLA_Converter_Module_'.ucfirst($table)))->newInstanceWithoutConstructor();
    $m->debug=(object)['log'=>$stub]; $m->get_import=new Cache_Handler; $m->bbcode_parser=$m->board=$stub;
    $m->old_db=$source; $m->trackers=['start_'.$table=>0];
    $import_session[$table.'_per_screen']=2;
    $cols=[$pk.' INTEGER PRIMARY KEY'];
    foreach($m->default_values as $k=>$v) {
        $int=in_array($k,$m->integer_fields);
        $bin=in_array($k,$m->binary_fields??[]);
        $extra=($table==='users' && $k==='username')?' COLLATE NOCASE UNIQUE':'';
        $cols[]='"'.$k.'" '.($int?'INTEGER DEFAULT 0':'TEXT'.$extra);
        $import_session['column_length'][$table][$k]=['def_type'=>$int?'int':($bin?'blob':'text'),'type'=>$int?'int':($bin?'bin':'char'),'length'=>$k==='username'?120:65535,'length_type'=>'char','min'=>'-2147483648','max'=>'4294967295'];
    }
    $db->run('CREATE TABLE m_'.$table.' ('.implode(',',$cols).')');
}
$db->run(<<<'SQL'
INSERT INTO m_users(uid,username,email) VALUES (83,'MergedUser7',''), (84,'MergedUser7_1',''), (85,'Existing','existing@example.invalid');
INSERT INTO m_forums(fid,name,parentlist,import_fid,pid) VALUES (1,'Original','1',0,0),(40,'Other','40',0,0);
INSERT INTO m_threads(tid,subject,firstpost) VALUES(104,'Unrelated',500);
INSERT INTO m_posts(pid,tid,message) VALUES(500,104,'Unrelated');
CREATE TABLE gdn_user (UserID INTEGER PRIMARY KEY, Name TEXT, Email TEXT DEFAULT '', Deleted INT DEFAULT 0, CountDiscussions INT DEFAULT 1, DateInserted TEXT DEFAULT '2022-01-01', DateLastActive TEXT DEFAULT '2024-01-01',DateOfBirth TEXT DEFAULT '1991-01-01',ShowEmail INT DEFAULT 0, HourOffset INT DEFAULT 0, InsertIPAddress TEXT DEFAULT '', LastIPAddress TEXT DEFAULT '', CountUnreadConversations INT DEFAULT 0, HashMethod TEXT DEFAULT 'none');
CREATE TABLE gdn_userrole (UserID INTEGER, RoleID INT);
INSERT INTO gdn_user(UserID, Name, Email, Deleted) VALUES
(7,'','',0),(8,'','',0),(9,'   ','',0),(10,'Taylor','t@example.invalid',0),(11,'Taylor','t2@example.invalid',0),(12,'0','',0),(13,'Existing','existing@example.invalid',0),(14,'System','',0),(15,'Deleted','',1),(16,NULL,'',0),(17,'Kaori','kaori@example.invalid',0),(18,'MergedUser7_2','',0);
INSERT INTO gdn_userrole SELECT UserID,8 FROM gdn_user;
CREATE TABLE gdn_category (CategoryID INT, ParentCategoryID INT, Name TEXT, Description TEXT DEFAULT '', Sort INT DEFAULT 0, AllowDiscussions INT DEFAULT 1);
INSERT INTO gdn_category (CategoryID, ParentCategoryID, Name) VALUES(-1,0,'Root'),(90,81,'Deep'),(81,30,'Child'),(30,-1,'Top'),(47,0,'Second'),(85,900,'Orphan'),(86,85,'Below orphan');
CREATE TABLE gdn_discussion (DiscussionID INTEGER, CategoryID INT, InsertUserID INT, Name TEXT, Body TEXT, Announce INT DEFAULT 0, CountViews INT DEFAULT 5, Closed INT DEFAULT 0, InsertIPAddress TEXT DEFAULT '', DateInserted TEXT DEFAULT '2026-01-01');
INSERT INTO gdn_discussion (DiscussionID,CategoryID,InsertUserID,Name,Body) VALUES(4,90,7,'Example','Opening'),(5,30,17,'Another','Opening 2');
CREATE TABLE gdn_comment (CommentID INTEGER, DiscussionID INT, InsertUserID INT, Body TEXT, DateInserted TEXT DEFAULT '2026-01-02', InsertIPAddress TEXT DEFAULT '');
INSERT INTO gdn_comment(CommentID,DiscussionID,InsertUserID,Body) VALUES(301,4,8,'Reply'),(302,4,10,'Reply 2'),(303,5,15,'Deleted user response'),(304,5,11,'Reply 3');
SQL);
$pass=$fail=0;
function expectTest($cond,$label){global $pass,$fail; if($cond){$pass++;} else {echo "FAIL $label\n"; $fail++;}}
function one($q){global $db;return $db->run($q)[0]??[];}
function countRows($tbl,$where){return one('SELECT COUNT(*) AS n FROM m_'.$tbl.' WHERE '.$where)['n'];}
foreach ($mods as $t=>$mod) {
    $n=$mod->fetch_total();
    if($t=='users') expectTest($n===10,'NULL username counted, system and deleted excluded');
    do { $mod->pre_setup(); $mod->get_import=new Cache_Handler(); $mod->import(); }
    while($mod->trackers['start_'.$t]<$n);
    if($t=='forums'){
        $mod->cleanup();
        $snapshot=$db->run('SELECT * FROM m_forums ORDER BY fid');
        $mod->cleanup();
        expectTest($snapshot===$db->run('SELECT * FROM m_forums ORDER BY fid'),'repeat cleanup');
    }
}
foreach([7,8,9,16] as $id) {
    $u=one('SELECT * FROM m_users WHERE import_uid='.$id);
    expectTest(!empty($u) && trim($u['username'])!=='' && $u['uid']>85,"distinct non-empty username $id");
}
expectTest(countRows('users','uid IN (83,84) AND import_uid=0')===2,'fallback collisions do not take existing users');
expectTest(countRows('users',"username='MergedUser7_2' AND import_uid=18 AND uid>85")===1,'source name reserved on a later page');
expectTest(countRows('users','import_uid IN (7,18)')===2,'no accidental merge with later real name');
expectTest(countRows('users',"username='0' AND import_uid=12")===1,'zero preserved');
expectTest(countRows('users','import_uid IN (10,11)')===2,'same display name different email');
expectTest(countRows('users','import_uid=13 AND uid=85')===1,'named match still merged');
expectTest(countRows('users','import_uid IN (14,15)')===0,'system and deleted users skipped');
expectTest(countRows('forums',"fid=40 AND parentlist='40' AND pid=0")===1,'existing forum intact');
$root=$import_session['parent_fid'];
expectTest($root===41 && countRows('forums',"fid=$root AND parentlist='$root' AND pid=0")===1,'wrapper has correct ID');
$ids=array_column($db->run('SELECT fid,import_fid FROM m_forums WHERE import_fid>0'),'fid','import_fid');
foreach ([30=>[],47=>[],81=>[30],90=>[30,81],85=>[],86=>[85]] as $old=>$anc) {
    $pathIds=[$root];foreach($anc as $a)$pathIds[]=$ids[$a];
    $pid=end($pathIds);$pathIds[]=$ids[$old];
    $pathList=implode(',',$pathIds);
    expectTest(countRows('forums',"import_fid=$old AND pid=$pid AND parentlist='$pathList'")===1,"forum $old => $pathList");
}
expectTest(countRows('threads','tid=104 AND firstpost=500')===1,'pre-existing thread unchanged');
foreach ([4=>[7,90],5=>[17,30]] as $src=>[$author,$cat]) {
    $t=one("SELECT * FROM m_threads WHERE import_tid=$src");
    $u=one("SELECT uid,username FROM m_users WHERE import_uid=$author");
    $p=one("SELECT * FROM m_posts WHERE tid=".$t['tid']." AND import_pid=0");
    expectTest($t['firstpost']==$p['pid'] && $p['uid']==($u['uid']??-1) && $p['username']==$u['username'],"first post and author for discussion $src");
    expectTest($t['username']===($u['username']??null) && $t['fid']==$ids[$cat],"thread author name and forum for $src");
}
foreach([301=>[8,4],302=>[10,4],303=>[15,5],304=>[11,5]] as $id=>[$author,$discussion]){
    $u=one("SELECT uid,username FROM m_users WHERE import_uid=$author") ?: ['uid'=>0,'username'=>'Guest'];
    $p=one("SELECT * FROM m_posts WHERE import_pid=$id");
    $t=one("SELECT * FROM m_threads WHERE import_tid=$discussion");
    expectTest($p['uid']==$u['uid'] && $p['username']===$u['username'] && $p['import_uid']===$author,"comment $id user, import id and name");
    expectTest($p['tid']===$t['tid'] && $p['fid']===$t['fid'] && $p['replyto']===$t['firstpost'] && $p['replyto']>0,"comment $id parent and reply relation");
}
if(getenv('CHECK_CYCLES')){
    $db->run("INSERT INTO m_forums (fid,import_fid,import_pid) VALUES(91,190,189),(92,189,190),(93,188,188),(94,187,188)");
    $mods['forums']->cleanup();
    foreach([91,92,93,94] as $fid) {
        $row=one("SELECT * FROM m_forums WHERE fid=$fid");
        $chain=explode(',',$row['parentlist']);
        $last=array_pop($chain);
        expectTest($chain[0]==$root && $last==$fid && end($chain)==$row['pid'] && !in_array($fid,$chain) && count($chain)===count(array_unique($chain)),"acyclic path $fid");
    }
    expectTest(countRows('forums','fid=94 AND pid=93')===1,'valid child of repaired self-referencing parent');
    unset($import_session['parent_fid']);
    $snap=$db->run('SELECT * FROM m_forums ORDER BY fid');
    $mods['forums']->cleanup();
    expectTest($snap===$db->run('SELECT * FROM m_forums ORDER BY fid'),'cleanup without parent_fid has no effect');
}
expectTest(!$warnings,'no runtime warnings');
foreach(array_keys($warnings) as $w)echo "$w\n";
echo "$pass passed, $fail failed\n";
exit((int)($fail>0));
