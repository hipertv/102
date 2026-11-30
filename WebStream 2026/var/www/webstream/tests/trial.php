<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Hermetic regression: extract actual functions, never load config/db or contact XUI.
$source = file_get_contents($argv[1] ?? dirname(__DIR__) . '/includes/xuione_api.php');
$wanted = ['xuioneAtualizaServer','xuioneTrialFlag','xuioneCreatedLineData','xuioneCollectLineRows',
    'xuioneExtractLineRows','xuioneVerifyCreatedLine','xuioneCreateTestLine',
    'xuioneCat146PreparePayload','xuioneCat146ConfirmCreate','xuioneCat146Ids','xuioneCat146Body'];
$tokens = token_get_all($source);
for ($i = 0; $i < count($tokens); $i++) {
    if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) continue;
    $j = $i + 1;
    while (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
    $name = is_array($tokens[$j]) ? $tokens[$j][1] : '';
    if (!in_array($name, $wanted, true)) continue;
    $code = ''; $depth = 0; $started = false;
    for (; $i < count($tokens); $i++) {
        $t = $tokens[$i]; $code .= is_array($t) ? $t[1] : $t;
        if ($t === '{') { $depth++; $started = true; }
        if ($t === '}' && --$depth === 0 && $started) break;
    }
    eval($code);
}
function check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $name);
    echo "PASS: $name\n";
}
function xuioneServerEndpoint(array $s): string { return 'http://127.0.0.1/unused'; }
function xuioneServerApiKey(array $s): string { return 'dummy'; }
function xuioneRandomCredential(int $n): string { return 'test-user'; }
function xuioneFastPackageIdByName(array $s, string $n): string { return '8'; }
function xuioneApiStatusError(array $j): string { return ''; }
function xuioneDecodeJsonResponse(array $r, string $a): array { return json_decode($r['body'], true, 512, JSON_THROW_ON_ERROR); }
function xuioneLinePackageBouquets(array $s, string $id, bool $trial): array { return $trial ? [3,4] : [99]; }
function xuioneLinePackageOutputs(array $s, string $id): array { return [1,2,3]; }
function xuioneCat146OwnerId(array $s): string { return '7'; }
function xuioneLocalExpiry(...$args): DateTimeImmutable { return $GLOBALS['expiry']; }
function xuioneCat146PostCreate(array $server, array $payload): array {
    $GLOBALS['last_payload'] = $payload;
    $GLOBALS['posts']++;
    check($payload['is_trial'] === '1' && !isset($payload['trial']), 'POST preserves CAT146 trial flag');
    check(str_contains(xuioneCat146Body($payload), 'access_output%5B%5D=3'), 'CAT146 form encoding');
    if (!empty($GLOBALS['post_error'])) throw new RuntimeException('Simulated POST timeout');
    return ['status'=>200,'body'=>json_encode($GLOBALS['create'])];
}
function xuioneHttpGet(...$args): array {
    $GLOBALS['gets'][] = $args[2];
    check($args[2] !== 'delete_line', 'never deletes a remote customer');
    if ($args[2] === 'get_line') {
        if ($args[4] === 10) {
            $row = $GLOBALS['row'];
            $row += ['member_id'=>7,'package_id'=>8,'enabled'=>1,'max_connections'=>1,'allowed_outputs'=>[1,2,3],'bouquet'=>[3,4]];
            return ['status'=>200,'body'=>json_encode(['data'=>$row])];
        }
        if (isset($GLOBALS['get_line_reply'])) return ['status'=>200,'body'=>json_encode(['data'=>$GLOBALS['get_line_reply']])];
        throw new RuntimeException('simulated unsupported get_line');
    }
    check(str_contains($args[5]['show_columns'], 'is_trial'), 'fallback requests is_trial');
    return ['status'=>200, 'body'=>json_encode(['data'=>[$GLOBALS['row']]])];
}
$server=['timezone'=>'America/Sao_Paulo','tenant_id'=>0,'id'=>1];
$plan=['remote_package_id'=>'8','duration_value'=>2,'duration_unit'=>'hours','connections'=>1];
$GLOBALS['expiry']=new DateTimeImmutable('+2 hours',new DateTimeZone('America/Sao_Paulo'));
foreach ([1,'1',true,'true',' TRUE '] as $v) check(xuioneTrialFlag($v) === 1, 'true flag '.json_encode($v));
foreach ([0,'0',false,'false',' FALSE '] as $v) check(xuioneTrialFlag($v) === 0, 'false flag '.json_encode($v));
foreach ([null,'',[],2,'unknown'] as $v) check(xuioneTrialFlag($v) === null, 'unknown flag '.json_encode($v));
check(xuioneCreatedLineData(['data'=>['trial'=>'false']])['is_trial'] === 0, 'parser rejects string false');
check(xuioneCreatedLineData(['data'=>['line'=>['id'=>23,'is_trial'=>'1']]])['is_trial'] === 1, 'nested line parser');
foreach ([['1',true], [null,false], ['0',false], ['false',false]] as [$flag,$success]) {
    $GLOBALS['posts']=0; $GLOBALS['gets']=[];
    $GLOBALS['create']=['data'=>['id'=>23,'username'=>'test-user','password'=>'dummy','exp_date'=>$GLOBALS['expiry']->format('Y-m-d H:i:s')]];
    $GLOBALS['row']=$GLOBALS['create']['data'];
    if ($flag !== null) $GLOBALS['row']['is_trial']=$flag;
    $result = null; $error = null;
    try { $result=xuioneCreateTestLine($server,$plan); }
    catch (RuntimeException $e) { $error=$e->getMessage(); }
    check($success ? ($result['remote_confirmed'] ?? false) === true : $error !== null, 'fallback trial='.json_encode($flag));
    if (!$success) check((str_contains($error,'exclusão automática') || str_contains($error,'novo create_line')), 'failure states no deletion');
    check($GLOBALS['posts'] === 1, 'no duplicate create');
    check(!in_array('delete_line',$GLOBALS['gets'],true), 'no delete');
}
// Authoritative false from fallback must override create response true, including integer zero.
$GLOBALS['posts']=0;
$GLOBALS['create']['data']['is_trial']=1;
$GLOBALS['create']['data']['id']='';
$GLOBALS['row']['is_trial']=0;
try { xuioneCreateTestLine($server,$plan); check(false,'zero override'); }
catch (RuntimeException $e) { check(str_contains($e->getMessage(),'is_trial=0'),'verified zero overrides create flag'); }
$GLOBALS['create']['data']['id']=23;
unset($GLOBALS['create']['data']['is_trial']);
$GLOBALS['row']['is_trial']=1;
$GLOBALS['get_line_reply']=$GLOBALS['create']['data'];
$GLOBALS['posts']=0;
$result=xuioneCreateTestLine($server,$plan);
check($result['remote_confirmed']===true,'get_line missing trial flag falls back to get_lines');
check($GLOBALS['posts']===1,'fallback never repeats create');
$GLOBALS['post_error']=true;$GLOBALS['posts']=0;
$result=xuioneCreateTestLine($server,$plan);
check($result['remote_confirmed']===true,'POST timeout reconciles exact created username');
check($GLOBALS['posts']===1,'POST timeout never repeats create');
$GLOBALS['row']['is_trial']=null;$GLOBALS['posts']=0;
try{xuioneCreateTestLine($server,$plan);check(false,'ambiguous timeout');}
catch(RuntimeException $e){check(str_contains($e->getMessage(),'Nenhum novo create_line'),'ambiguous timeout asks for reconciliation');}
check($GLOBALS['posts']===1,'ambiguous timeout creates once');
$GLOBALS['post_error']=false;
$GLOBALS['get_line_reply']['is_trial']=1;
$GLOBALS['row']['is_trial']=1;
$GLOBALS['posts']=0;
xuioneCreateTestLine(['id'=>2,'tenant_id'=>3,'timezone'=>'America/Sao_Paulo'],
    ['remote_package_id'=>'8','duration_value'=>2,'duration_unit'=>'hours','connections'=>1]);
check(json_decode($GLOBALS['last_payload']['bouquets_selected'],true)===[3,4],'trial bouquets only');
check($GLOBALS['last_payload']['exp_date']===$GLOBALS['expiry']->format('Y-m-d H:i:s') && $GLOBALS['posts']===1,'one dated POST');
echo "ALL REGRESSIONS PASSED; no network or database used.\n";

