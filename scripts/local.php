<?php
if(PHP_SAPI!=='cli')exit;
chdir(dirname(__DIR__));
function batches(string $sql):array {
 $sql=preg_replace('/^\s*--.*$/m','',$sql);
 $out=[];$sep=';';$buf='';
 foreach(explode("\n",$sql) as $line){
    $line=rtrim($line);
    if(str_starts_with($line,'DELIMITER ')){$sep=trim(substr($line,10));continue;}
    if(trim($line)==='')continue;
    $buf.=$line."\n";
    if(str_ends_with($line,$sep)){
        $out[]=substr(rtrim($buf),0,-strlen($sep));$buf='';
    }
 }
 if(trim($buf)!=='')throw new RuntimeException('Incomplete SQL');
 return $out;
}
$queries=batches(file_get_contents('sql/install.sql'));
if(($argv[1]??'')==='check'){foreach($queries as $i=>$q)echo $i.' '.substr($q,0,34)."\n";exit;}
try{
 if(!extension_loaded('pdo_mysql'))throw new Exception("Enable pdo_mysql in php.ini.");
 if(!file_exists('config/db.php'))copy('config/db.example.php','config/db.php');
 if(($argv[1]??'')==='install'){
  if(strlen(getenv('PH_NEW_PASSWORD')?:'')<12)throw new Exception('Use at least 12 characters for the demo password.');
  $db=new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4','root',getenv('PH_INSTALL_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::MYSQL_ATTR_MULTI_STATEMENTS=>false]);
  $v=$db->query('SELECT VERSION()')->fetchColumn();
  if(stripos($v,'maria')!==false||version_compare($v,'8.0.16','<'))throw new Exception('MySQL 8.0.16+ required.');
  if($db->query("SELECT COUNT(*) FROM mysql.user WHERE User='taskmate_app'")->fetchColumn())throw new Exception('taskmate_app already exists. No changes made.');
  foreach($queries as $q)$db->exec($q);
  $pw='Tm2!'.bin2hex(random_bytes(20));
  foreach(batches(file_get_contents('sql/privileges.sql')) as $q)if(!str_starts_with(trim($q),'SHOW'))$db->exec(str_replace('REPLACE_WITH_A_UNIQUE_PASSWORD',$pw,$q));
  file_put_contents('config/local.key',$pw,LOCK_EX);
  putenv('PH_DB_PASSWORD='.$pw);
  require 'scripts/seed-demo.php';
 }else{
  require 'config/db.php';
  echo 'Database ready. Tables and views: '.count($pdo->query('SHOW FULL TABLES')->fetchAll()).PHP_EOL;
 }
}catch(Throwable $e){fwrite(STDERR,'Setup stopped. '.$e->getMessage().PHP_EOL);exit(1);}
