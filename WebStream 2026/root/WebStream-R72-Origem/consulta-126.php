<?php
declare(strict_types=1);
// Pilot only. Feed through stdin under the WebStream service user from its root.
if (PHP_SAPI!=='cli' || getcwd()!=='/var/www/webstream') exit(1);
ini_set('display_errors','0'); ini_set('zend.exception_ignore_args','1');
$_SERVER['HTTP_HOST']='webstream.com.br'; define('WS_R7_EXISTING_DATABASE',true);
require_once 'includes/ws_renew_intent.php'; require_once 'includes/ws_r7_lab.php';
$step='semente';
try {
 $seed=json_decode(wsR7Private('/var/tmp/webstream-r7-lab01.QwUQKv/semente.json'),true,512,JSON_THROW_ON_ERROR);
 $seal=$seed['seal']??'';unset($seed['seal']);
 if (!hash_equals(hash_hmac('sha256',json_encode($seed,JSON_THROW_ON_ERROR),PANEL_APP_SECRET),$seal)||$seed['scope']!==[0,1]||$seed['at']<time()-86400||$seed['at']>time()) throw new RuntimeException();
 $step='escopo'; $s=panelGetServer(1); if (!$s||panelTenantId()!==0||wsR7Scope($s)!==[0,1]||$s['status']!=='active') throw new RuntimeException();
 $db=panelDb(); $db->exec('PRAGMA query_only=ON');
 if ((wsR7Policy($db,$s)['state']??'')!=='hold') throw new RuntimeException();
 wsR7Transport($s);
 $step='linha descartavel'; $line=wsRenewReadLine($s,'126',$seed['start']['user']);
 if (!hash_equals($seed['start']['pass'],$line['password'])||$line['is_trial']!==1||$line['disabled']!==0||wsRenewOwner($line['row'])!=='1') throw new RuntimeException();
 foreach(['clients','generated_tests'] as $t) if(wsRenewQuery($db,"SELECT 1 FROM $t WHERE server_id=? AND (remote_line_id=? OR username=?) LIMIT 1",[1,'126',$seed['start']['user']])->fetchColumn())throw new RuntimeException();
 if(wsRenewQuery($db,'SELECT 1 FROM ws_renew_intents i JOIN clients c ON c.id=i.client WHERE c.server_id=? AND i.remote=? LIMIT 1',[1,'126'])->fetchColumn())throw new RuntimeException();
 if(wsRenewQuery($db,'SELECT 1 FROM ws_r7_lab WHERE token=?',[$seed['token']])->fetchColumn())throw new RuntimeException();
 $step='plano';$p=panelGetPlan(30);
 if(!$p||(int)$p['tenant_id']!==0||(int)$p['server_id']!==1||$p['status']!=='active'||(int)$p['is_test']!==0||(string)$p['remote_package_id']!=='1')throw new RuntimeException();
 $step='pacote de destino';$r=wsRenewItem(wsRenewRead($s,'get_package',['id'=>'1']),['id'=>'1']);if((string)($r['id']??'')!=='1')throw new RuntimeException();
 $current=wsRenewAccessIds($line['row'],'bouquet');$outputs=wsRenewAccessIds($line['row'],'allowed_outputs');
 $dest=xuioneCat146Ids($r['bouquets']??$r['bouquet']??$r['bouquets_selected']??$r['bouquet_ids']??null);
 $formats=xuioneCat146Ids($r['output_formats']??null);
 $out=['linha'=>'126','identidade'=>'ok','trial'=>1,'pacote_origem'=>$line['package_id']===''?'nao informado':$line['package_id'],
 'plano_destino'=>30,'pacote_destino'=>1,'bouquets_linha'=>$current,'bouquets_destino'=>$dest,'bouquets_faltando'=>array_values(array_diff($current,$dest)),
 'saidas_faltando'=>array_values(array_diff($outputs,$formats)), 'restricoes_presentes'=>isset($line['row']['allowed_ips'],$line['row']['allowed_ua']),
 'duracao_plano_local'=>(int)$p['duration_value'],'unidade_plano_local'=>in_array($p['duration_unit'],['minutes','hours','days','months','years'],true)?$p['duration_unit']:'desconhecida'];
 foreach(['is_trial','is_official','official_credits','official_duration','trial_credits'] as $k){$v=$r[$k]??null;$out[$k]=is_scalar($v)&&preg_match('/^\d+(?:\.\d+)?$/D',(string)$v)?(string)$v:null;}
 echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
 echo "POST AO XUI: NAO\nCUSTO DA EDICAO: AINDA NAO COMPROVADO\n";
} catch(Throwable $e){echo 'CONSULTA BLOQUEADA: '.$step.PHP_EOL;echo 'ARQUIVO: '.basename($e->getFile()).' LINHA: '.$e->getLine().PHP_EOL;exit(1);}
