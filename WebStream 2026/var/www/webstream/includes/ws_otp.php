<?php
declare(strict_types=1);
require_once __DIR__.'/ws_saas_billing.php';
require_once __DIR__.'/ws_upgrade.php';

function wsUpgradeOtpHash(string $value): string {
    return hash_hmac('sha256', $value, PANEL_APP_SECRET);
}
function wsUpgradeVerifyOtp(string $phone,string $code): bool {
    panelStartSession();
    $record=$_SESSION['ws_signup_otp']??null;
    if (!is_array($record) || (int)($record['expires']??0)<time() || (int)($record['attempts']??0)>=5) return false;
    if (!preg_match('/^\d{6}$/D',$code)) return false;
    $_SESSION['ws_signup_otp']['attempts']=(int)($record['attempts']??0)+1;
    return hash_equals((string)$record['phone_hash'],wsUpgradeOtpHash($phone))
        && hash_equals((string)$record['code_hash'],wsUpgradeOtpHash($code.'|'.$phone));
}
function wsUpgradeSendOtp(string $rawPhone,string $ip): void {
    panelStartSession();
    if (!wsUpgradeRequiresOtp()) throw new RuntimeException('Confirmação de WhatsApp indisponível.');
    if (whiteLabelCurrentTenantId()!==0) throw new RuntimeException('Cadastro não disponível neste domínio.');
    $phone=wsPhone($rawPhone);
    if (!preg_match('/^[0-9a-f:.]{3,48}$/i',$ip)) $ip='unknown';
    wsUpgradeSchema();$db=panelDb();
    $ipHash=wsUpgradeOtpHash('ip:'.$ip);$phoneHash=wsUpgradeOtpHash('phone:'.$phone);
    $from=time()-3600;
    $stmt=$db->prepare('SELECT COUNT(*) FROM ws_upgrade_otp_requests WHERE created_at>=? AND (ip_hash=? OR phone_hash=?)');
    $stmt->execute([$from,$ipHash,$phoneHash]);
    if ((int)$stmt->fetchColumn()>=3) throw new RuntimeException('Limite de solicitações atingido. Tente novamente mais tarde.');
    $code=(string)random_int(100000,999999);
    // Reservar antes de chamar a rede: falhas incertas não disparam códigos duplicados.
    $db->prepare('INSERT INTO ws_upgrade_otp_requests(ip_hash,phone_hash,created_at) VALUES(?,?,?)')->execute([$ipHash,$phoneHash,time()]);
    $actor=wsSaasMessagingActor();
    wsSend($actor,$phone,'WEBSTREAM: seu código de confirmação é '.$code.'. Válido por 10 minutos. Nunca compartilhe este código.');
    $_SESSION['ws_signup_otp']=['phone_hash'=>wsUpgradeOtpHash($phone),'code_hash'=>wsUpgradeOtpHash($code.'|'.$phone),'expires'=>time()+600,'attempts'=>0];
}
