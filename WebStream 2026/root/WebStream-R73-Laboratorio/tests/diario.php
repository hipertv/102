<?php
declare(strict_types=1);
if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) {fwrite(STDERR,"PDO SQLite ausente.\n");exit(2);}
require $argv[1].'/includes/ws_renew_r7.php';
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
wsR7Schema($db);
$db->exec("INSERT INTO ws_r7_servers(tenant,server,state) VALUES(0,1,'hold')");
$q=$db->prepare("INSERT INTO ws_r7_lab VALUES(?,?,?,?,?,?,?,?,?,'r73-reserved',?)");
$args=['synthetic-token',0,1,1,'synthetic-proof','{}','126',12345,-1,'experimental'];$q->execute($args);
try {$q->execute($args);throw new LogicException('Duplicate accepted');}catch(PDOException $e){echo "OK SQLite: reserva única por token\n";}
$q=$db->prepare('SELECT 1 FROM ws_r7_lab WHERE token=? OR (tenant=? AND server=? AND line_id=?) LIMIT 1');$q->execute(['new-token',0,1,'126']);if(!$q->fetchColumn())throw new RuntimeException('Replay');echo "OK SQLite: nova semente na mesma linha encontra reserva\n";
$q->execute(['new-token',3,2,'126']);if($q->fetchColumn())throw new RuntimeException('Scope leak');echo "OK SQLite: escopo distinto não herda reserva\n";
$db->exec("UPDATE ws_r7_lab SET stage='r73-observed' WHERE token='synthetic-token' AND tenant=0 AND server=1 AND stage='r73-reserved'");
if($db->query("SELECT COUNT(*) FROM ws_r7_lab WHERE stage='verified'")->fetchColumn()!=0)throw new RuntimeException('Certifiable');echo "OK SQLite: resultado experimental não certificável\n";
if($db->query('SELECT state FROM ws_r7_servers')->fetchColumn()!=='hold')throw new RuntimeException('Server unheld');echo "OK SQLite: servidor permanece isolado\n";
