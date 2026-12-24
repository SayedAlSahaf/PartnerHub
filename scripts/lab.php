<?php
if(PHP_SAPI!=='cli')exit;
chdir(dirname(__DIR__));
try{
 if(PHP_VERSION_ID<80100 || !extension_loaded('pdo_mysql')) throw new Exception('Use PHP 8.1+ with PDO MySQL.');
 $home=getenv('USERPROFILE') ?: getenv('HOME');
 if(!$home) throw new Exception('No home directory.');
 $file=$home.'/.taskmate-partnerhub.json';
 $db='partnerhub_lab';
 if(!file_exists($file)){
  $owner=trim(readline_lab('New owner email: '));
  if(!filter_var($owner,FILTER_VALIDATE_EMAIL)||strlen($owner)>150) throw new Exception('Invalid email.');
  $port=(int)(readline_lab('Local database port [3306]: ') ?: 3306);
  $user=readline_lab('Local installer user [root]: ') ?: 'root';
  $pass=getenv('PH_INSTALL_PASSWORD');
  if($pass===false && PHP_OS_FAMILY==='Windows'){
   $pass=rtrim((string)shell_exec('powershell -NoProfile -Command "$p=Read-Host -AsSecureString -Prompt \'Database password (Enter for blank)\'; [Net.NetworkCredential]::new(\'\',$p).Password"'),"\r\n");
  }
  $dsn="mysql:host=127.0.0.1;port=$port;charset=utf8mb4";
  $pdo=new PDO($dsn,$user,$pass===false?'':$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  if($pdo->query("SHOW DATABASES LIKE 'partnerhub_lab'")->fetchColumn()) throw new Exception('Existing database detected. Restore the matching profile or use a clean local server.');
  $pdo->exec("CREATE DATABASE partnerhub_lab CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
  $pdo->exec('USE partnerhub_lab');
  foreach(file('sql/setup.sql') as $line){
   if(!preg_match('~^SOURCE (sql/[a-zA-Z0-9_/.-]+);~',$line,$m))continue;
   $delimiter=';';$sql='';
   foreach(file($m[1]) as $part){
    if(str_starts_with($part,'DELIMITER ')){$delimiter=trim(substr($part,10));continue;}
    $sql.=$part;
    if(!str_ends_with(rtrim($sql),$delimiter))continue;
    $pdo->exec(substr(rtrim($sql),0,-strlen($delimiter)));$sql='';
   }
   if(trim($sql)!=='')throw new Exception('Incomplete statement in '.$m[1]);
  }
  $pw=bin2hex(random_bytes(24));$key=bin2hex(random_bytes(16));
  $app='phlab_'.bin2hex(random_bytes(4));
  foreach(file('sql/privileges.sql') as $line){
   if(!preg_match('/^(GRANT|CREATE USER)/',$line))continue;
   $pdo->exec(str_replace(['partnerhub_app','partnerhub.','REPLACE_WITH_A_UNIQUE_PASSWORD','localhost'],[$app,'partnerhub_lab.',$pw,'127.0.0.1'],$line));
  }
  $cfg=compact('owner','port','pw','app','key');
  $pdo=null;umask(0077);
  if(!file_put_contents($file,json_encode($cfg)))throw new Exception('Cannot save local profile.');
 }
 $cfg=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
 foreach(['PH_LAB'=>'1','PH_DB_HOST'=>'127.0.0.1','PH_DB_PORT'=>$cfg['port'],'PH_DB_NAME'=>$db,'PH_DB_USER'=>$cfg['app'],'PH_DB_PASSWORD'=>$cfg['pw'],'PH_OWNER_EMAIL'=>$cfg['owner'],'PH_SETUP_KEY'=>$cfg['key']] as $k=>$v)putenv("$k=$v");
 putenv('PH_INSTALL_PASSWORD');
 if(!file_exists('config/db.php'))copy('config/db.example.php','config/db.php');
 require 'config/db.php';
 if((int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()!==35)throw new Exception('Schema check failed.');
 if(!$pdo->query('SELECT 1 FROM users LIMIT 1')->fetchColumn())echo "Private setup key (do not project): ".$cfg['key'].PHP_EOL;
 echo "Owner: ".$cfg['owner']." | Open http://127.0.0.1:8080/login.php | Ctrl+C to stop".PHP_EOL;
 $pdo=null;
 passthru(escapeshellarg(PHP_BINARY).' -S 127.0.0.1:8080 -t public');
}catch(Throwable $e){fwrite(STDERR,"Setup stopped. Check the local server, credentials and database privileges. ".$e->getMessage().PHP_EOL);exit(1);}
function readline_lab($prompt){echo $prompt;return trim((string)fgets(STDIN));}
