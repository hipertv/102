<?php
declare(strict_types=1);
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
@ini_set('log_errors', '1');

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/settings.php';

panelStartSession();
$user = panelRequireLogin(true);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function settingsOut(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    if (!panelIsSuperAdmin($user)) {
        throw new RuntimeException('Somente o Super Admin pode alterar estas configurações globais.');
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new RuntimeException('Método inválido.');
    }
    if (!panelCheckCsrf((string)($_POST['_csrf'] ?? $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        settingsOut(['ok'=>false,'error'=>'Sessão expirada. Atualize a página.'], 419);
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_general') {
        $name = trim((string)($_POST['name'] ?? ''));
        $nameLength = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : preg_match_all('/./us', $name);
        if ($nameLength === false || $nameLength > 80) throw new InvalidArgumentException('O nome pode ter no máximo 80 caracteres.');

        $currency = strtoupper(trim((string)($_POST['currency'] ?? 'BRL')));
        if (!in_array($currency, ['BRL','USD','EUR'], true)) $currency = 'BRL';

        $language = trim((string)($_POST['language'] ?? 'pt-BR'));
        if (!in_array($language, ['pt-BR','en-US','es-ES'], true)) $language = 'pt-BR';

        $timezone = trim((string)($_POST['timezone'] ?? 'America/Sao_Paulo'));
        if (!in_array($timezone, timezone_identifiers_list(), true)) $timezone = 'America/Sao_Paulo';

        panelSaveSettings([
            'general.name' => $name,
            'style.brand_name_customized' => '1',
            'general.telegram_url' => panelSettingsSafeUrl((string)($_POST['telegram_url'] ?? '')),
            'general.whatsapp_url' => panelSettingsSafeUrl((string)($_POST['whatsapp_url'] ?? '')),
            'general.tickets_enabled' => ((string)($_POST['tickets_enabled'] ?? '1') === '1') ? '1' : '0',
            'general.currency' => $currency,
            'general.language' => $language,
            'general.timezone' => $timezone,
            'general.login_popup_enabled' => ((string)($_POST['login_popup_enabled'] ?? '0') === '1') ? '1' : '0',
            'general.login_popup_html' => panelSettingsSanitizeRichHtml((string)($_POST['login_popup_html'] ?? '')),
        ]);
        settingsOut(['ok'=>true,'message'=>'Configurações gerais salvas com sucesso.']);
    }

    if ($action === 'save_clients') {
        $format = (string)($_POST['credential_format'] ?? 'numeric');
        if (!in_array($format, ['numeric','letters','alphanumeric'], true)) $format = 'numeric';
        $min = max(4, min(64, (int)($_POST['min_credential_length'] ?? 9)));
        $max = max($min, min(128, (int)($_POST['max_random_length'] ?? 20)));
        $trust = (string)($_POST['trust_days_behavior'] ?? 'add_original');
        if (!in_array($trust, ['add_original','add_today'], true)) $trust = 'add_original';

        panelSaveSettings([
            'clients.credential_format' => $format,
            'clients.min_credential_length' => (string)$min,
            'clients.max_random_length' => (string)$max,
            'clients.delete_expired_clients_days' => (string)max(0, min(3650, (int)($_POST['delete_expired_clients_days'] ?? 3))),
            'clients.delete_expired_tests_days' => (string)max(0, min(3650, (int)($_POST['delete_expired_tests_days'] ?? 3))),
            'clients.trust_days_behavior' => $trust,
            'clients.allow_server_migration' => ((string)($_POST['allow_server_migration'] ?? '1') === '1') ? '1' : '0',
            'clients.allow_higher_connections_migration' => ((string)($_POST['allow_higher_connections_migration'] ?? '1') === '1') ? '1' : '0',
            'clients.expiry_at_2359' => ((string)($_POST['expiry_at_2359'] ?? '1') === '1') ? '1' : '0',
            'clients.expiry_may_cross_month' => ((string)($_POST['expiry_may_cross_month'] ?? '0') === '1') ? '1' : '0',
            'clients.ignore_plan_value_on_renew' => ((string)($_POST['ignore_plan_value_on_renew'] ?? '0') === '1') ? '1' : '0',
            'clients.randomize_password_on_migrate' => ((string)($_POST['randomize_password_on_migrate'] ?? '1') === '1') ? '1' : '0',
            'clients.disallowed_sequences' => substr(trim((string)($_POST['disallowed_sequences'] ?? '')), 0, 500),
            'clients.chatbot_unlimited_tests' => ((string)($_POST['chatbot_unlimited_tests'] ?? '0') === '1') ? '1' : '0',
        ]);
        settingsOut(['ok'=>true,'message'=>'Configurações dos clientes salvas com sucesso.']);
    }

    if ($action === 'save_resellers') {
        $roleIds = $_POST['no_recharge_role_ids'] ?? [];
        if (!is_array($roleIds)) $roleIds = [];
        $roleIds = array_values(array_unique(array_filter(array_map('intval', $roleIds), fn($v)=>$v>0)));

        $charge = (string)($_POST['migration_charge_mode'] ?? 'none');
        if (!in_array($charge, ['none','daily_0033'], true)) $charge = 'none';

        panelSaveSettings([
            'resellers.inactive_message' => substr(trim((string)($_POST['inactive_message'] ?? '')), 0, 500),
            'resellers.min_create_credits' => (string)max(0, min(1000000, (int)($_POST['min_create_credits'] ?? 10))),
            'resellers.min_transfer_credits' => (string)max(0, min(1000000, (int)($_POST['min_transfer_credits'] ?? 10))),
            'resellers.min_test_credits' => (string)max(0, min(1000000, (int)($_POST['min_test_credits'] ?? 1))),
            'resellers.allow_configure_connections' => ((string)($_POST['allow_configure_connections'] ?? '1') === '1') ? '1' : '0',
            'resellers.allow_reduce_connections' => ((string)($_POST['allow_reduce_connections'] ?? '0') === '1') ? '1' : '0',
            'resellers.max_client_connections' => (string)max(1, min(1000, (int)($_POST['max_client_connections'] ?? 2))),
            'resellers.migration_charge_mode' => $charge,
            'resellers.require_password_symbol' => ((string)($_POST['require_password_symbol'] ?? '1') === '1') ? '1' : '0',
            'resellers.allow_login_zero_credits' => ((string)($_POST['allow_login_zero_credits'] ?? '1') === '1') ? '1' : '0',
            'resellers.allow_test_zero_credits' => ((string)($_POST['allow_test_zero_credits'] ?? '0') === '1') ? '1' : '0',
            'resellers.idle_minutes' => (string)max(5, min(1440, (int)($_POST['idle_minutes'] ?? 30))),
            'resellers.no_recharge_role_ids' => json_encode($roleIds, JSON_UNESCAPED_UNICODE),
            'resellers.require_client_expiry_after_monthly' => ((string)($_POST['require_client_expiry_after_monthly'] ?? '1') === '1') ? '1' : '0',
            'resellers.block_delete_days_before_monthly' => (string)max(0, min(3650, (int)($_POST['block_delete_days_before_monthly'] ?? 0))),
            'resellers.max_deletes_24h' => (string)max(0, min(1000000, (int)($_POST['max_deletes_24h'] ?? 0))),
            'resellers.allow_inactive_login_with_monthly' => ((string)($_POST['allow_inactive_login_with_monthly'] ?? '0') === '1') ? '1' : '0',
            'resellers.referral_enabled' => ((string)($_POST['referral_enabled'] ?? '1') === '1') ? '1' : '0',
        ]);
        settingsOut(['ok'=>true,'message'=>'Configurações de revendas salvas com sucesso.']);
    }


    if ($action === 'save_domain') {
        $custom = trim((string)($_POST['custom_host'] ?? ''));
        if ($custom !== '') $custom = panelNormalizeHostname($custom);
        $tenantIdDomain = whiteLabelCurrentTenantId();
        if ($tenantIdDomain < 0) throw new InvalidArgumentException('Painel não encontrado.');
        $dbDomain = panelDb();
        $dbDomain->beginTransaction();
        try {
            // Valida antes de salvar qualquer preferência do domínio.
            if ($custom !== '') {
                if ($tenantIdDomain > 0 && in_array($custom, panelMasterHosts(), true)) {
                    throw new InvalidArgumentException('Este domínio é reservado à administração WebStream.');
                }
                $checkDomain = $dbDomain->prepare("
                    SELECT id
                    FROM white_label_tenants
                    WHERE id <> :id
                      AND (
                        LOWER(TRIM(COALESCE(custom_domain,''))) = :domain
                        OR LOWER(TRIM(subdomain)) || '.webstream.com.br' = :domain
                      )
                    LIMIT 1
                ");
                $checkDomain->execute([':id' => $tenantIdDomain, ':domain' => $custom]);
                if ($checkDomain->fetchColumn()) {
                    throw new InvalidArgumentException('Este domínio já está vinculado a outro painel.');
                }
            }
            $origin = trim(panelSetting('domain.origin_host', ''));
            if ($origin === '') {
                $origin = panelRequestHost();
                if ($origin !== '') {
                    try { $origin = panelNormalizeHostname($origin); } catch (Throwable $e) { $origin = ''; }
                }
            }
            panelSaveSettings([
                'domain.origin_host' => $origin,
                'domain.custom_host' => $custom,
                'domain.last_test_status' => '',
                'domain.last_test_detail' => '',
                'domain.last_test_at' => '',
            ]);
            if ($tenantIdDomain > 0) {
                $dbDomain->prepare('UPDATE white_label_tenants SET custom_domain=:domain WHERE id=:id')
                    ->execute([':domain' => $custom !== '' ? $custom : null, ':id' => $tenantIdDomain]);
            }
            $dbDomain->commit();
        } catch (Throwable $e) {
            if ($dbDomain->inTransaction()) $dbDomain->rollBack();
            throw $e;
        }
        settingsOut(['ok'=>true,'message'=>'Configuração de domínio salva com sucesso.','reload'=>true]);
    }

    if ($action === 'clear_domain') {
        $tenantIdDomain = whiteLabelCurrentTenantId();
        if ($tenantIdDomain < 0) throw new InvalidArgumentException('Painel não encontrado.');
        $dbDomain = panelDb();
        $dbDomain->beginTransaction();
        try {
            $canonicalHost = 'webstream.com.br';
            if ($tenantIdDomain > 0) {
                $canonicalQuery = $dbDomain->prepare('SELECT subdomain FROM white_label_tenants WHERE id=:id LIMIT 1');
                $canonicalQuery->execute([':id' => $tenantIdDomain]);
                $canonicalSlug = strtolower(trim((string)$canonicalQuery->fetchColumn()));
                if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $canonicalSlug)) {
                    throw new RuntimeException('O endereço canônico deste painel é inválido.');
                }
                $canonicalHost = $canonicalSlug . '.webstream.com.br';
            }
            panelSaveSettings([
                'domain.custom_host' => '',
                'domain.last_test_status' => '',
                'domain.last_test_detail' => '',
                'domain.last_test_at' => '',
            ]);
            if ($tenantIdDomain > 0) {
                $dbDomain->prepare('UPDATE white_label_tenants SET custom_domain=NULL WHERE id=:id')
                    ->execute([':id' => $tenantIdDomain]);
            }
            $dbDomain->commit();
        } catch (Throwable $e) {
            if ($dbDomain->inTransaction()) $dbDomain->rollBack();
            throw $e;
        }
        settingsOut(['ok'=>true,'message'=>'Domínio personalizado removido.','reload'=>true,'canonical_url'=>'https://' . $canonicalHost . '/dominio.php']);
    }

    if ($action === 'test_domain') {
        $host = trim((string)($_POST['custom_host'] ?? panelDomainCustomHost()));
        if ($host === '') throw new InvalidArgumentException('Informe e salve o domínio que deseja testar.');
        $host = panelNormalizeHostname($host);
        $result = panelDomainDnsCheck($host);
        $status = !empty($result['ok']) ? 'ok' : 'error';
        $detail = (string)($result['detail'] ?? '');
        $now = date('Y-m-d H:i:s');
        panelSaveSettings([
            'domain.last_test_status' => $status,
            'domain.last_test_detail' => $detail,
            'domain.last_test_at' => $now,
        ]);
        settingsOut(['ok'=>true,'dns_ok'=>!empty($result['ok']),'match'=>!empty($result['match']),'detail'=>$detail,'records'=>$result['records'] ?? [],'tested_at'=>$now]);
    }

    if ($action === 'save_maintenance') {
        $message = trim((string)($_POST['message'] ?? ''));
        if ($message === '') $message = 'Aguarde a atualização.';
        panelSaveSettings([
            'maintenance.enabled' => ((string)($_POST['enabled'] ?? '0') === '1') ? '1' : '0',
            'maintenance.message' => substr($message, 0, 1000),
        ]);
        settingsOut(['ok'=>true,'message'=>'Configurações de manutenção salvas com sucesso.']);
    }

    if ($action === 'save_style') {
        $hex = static function(string $value, string $fallback): string {
            $value = strtoupper(trim($value));
            return preg_match('/^#[0-9A-F]{6}$/', $value) ? $value : $fallback;
        };

        $saveUpload = static function(string $field, string $oldPath): string {
            if (!isset($_FILES[$field]) || !is_array($_FILES[$field]) || (int)($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                return $oldPath;
            }
            $file = $_FILES[$field];
            if ((int)$file['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Falha ao enviar a logo.');
            if ((int)$file['size'] <= 0 || (int)$file['size'] > 5 * 1024 * 1024) throw new InvalidArgumentException('A logo deve ter no máximo 5 MB.');
            $tmp = (string)$file['tmp_name'];
            if (!is_uploaded_file($tmp)) throw new RuntimeException('Upload inválido.');

            $original = strtolower((string)($file['name'] ?? 'logo'));
            $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
            $allowed = ['png','jpg','jpeg','webp','gif','svg'];
            if (!in_array($ext, $allowed, true)) throw new InvalidArgumentException('Formato de logo não permitido.');

            $tenantIdForUpload = function_exists('whiteLabelCurrentTenantId')
                ? (int)whiteLabelCurrentTenantId()
                : 0;

            $relativeUploadDir = $tenantIdForUpload > 0
                ? 'assets/uploads/white-label/' . $tenantIdForUpload
                : 'assets/uploads/branding';

            $dir = __DIR__ . '/' . $relativeUploadDir;
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível criar a pasta de branding.');
            $deny = $dir . '/.htaccess';
            if (!is_file($deny)) @file_put_contents($deny, "Options -Indexes\n<FilesMatch \\\"\\.(php|phtml|phar|cgi|pl|sh)$\\\">\nRequire all denied\n</FilesMatch>\n");

            $filename = $field . '-' . bin2hex(random_bytes(8)) . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
            $dest = $dir . '/' . $filename;

            if ($ext === 'svg') {
                $svg = @file_get_contents($tmp);
                if (!is_string($svg) || stripos($svg, '<svg') === false) throw new InvalidArgumentException('SVG inválido.');
                $svg = preg_replace('~<(script|foreignObject|iframe|object|embed)[^>]*>.*?</\\1>~is', '', $svg) ?? '';
                $svg = preg_replace('/\\s+on[a-z]+\\s*=\\s*("[^"]*"|\'[^\']*\'|[^\\s>]+)/iu', '', $svg) ?? '';
                $svg = preg_replace('/(?:href|xlink:href)\\s*=\\s*(["\'])\\s*(?:javascript:|https?:|data:text\\/html)[^"\']*\\1/iu', '', $svg) ?? '';
                if (@file_put_contents($dest, $svg, LOCK_EX) === false) throw new RuntimeException('Não foi possível salvar a logo SVG.');
            } else {
                $info = @getimagesize($tmp);
                if (!is_array($info) || empty($info['mime']) || !str_starts_with((string)$info['mime'], 'image/')) throw new InvalidArgumentException('O arquivo enviado não é uma imagem válida.');
                if (!@move_uploaded_file($tmp, $dest)) throw new RuntimeException('Não foi possível salvar a logo.');
            }
            return $relativeUploadDir . '/' . $filename;
        };

        /* ================= LOGO TENANT ISOLADA ================= */

        $tenantId = function_exists('whiteLabelCurrentTenantId')
            ? (int)whiteLabelCurrentTenantId()
            : 0;

        $tenantLogoOld = '';

        if ($tenantId > 0) {
            $stTenantLogo = panelDb()->prepare(
                "SELECT logo FROM white_label_tenants WHERE id=:id LIMIT 1"
            );

            $stTenantLogo->execute([
                ':id' => $tenantId
            ]);

            $tenantLogoOld = trim((string)($stTenantLogo->fetchColumn() ?: ''));
        }

        $darkOld = $tenantId > 0
            ? ($tenantLogoOld !== '' ? $tenantLogoOld : 'assets/img/login-logo.png')
            : panelSetting('style.logo_dark', 'assets/img/login-logo.png');

        $lightOld = $tenantId > 0
            ? ($tenantLogoOld !== '' ? $tenantLogoOld : 'assets/img/login-logo.png')
            : panelSetting('style.logo_light', 'assets/img/login-logo.png');

        $hasDarkUpload =
            isset($_FILES['logo_dark']) &&
            is_array($_FILES['logo_dark']) &&
            (int)($_FILES['logo_dark']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;

        $hasLightUpload =
            isset($_FILES['logo_light']) &&
            is_array($_FILES['logo_light']) &&
            (int)($_FILES['logo_light']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;

        $resetTenantLogo =
            !empty($_POST['reset_logo_dark']) ||
            !empty($_POST['reset_logo_light']);

        $dark = !empty($_POST['reset_logo_dark'])
            ? 'assets/img/login-logo.png'
            : $saveUpload('logo_dark', $darkOld);

        $light = !empty($_POST['reset_logo_light'])
            ? 'assets/img/login-logo.png'
            : $saveUpload('logo_light', $lightOld);

        $sidebar = (string)($_POST['light_sidebar'] ?? 'dark');

        if (!in_array($sidebar, ['dark','light'], true)) {
            $sidebar = 'dark';
        }

        /*
         * CLIENTE WHITE LABEL:
         * não pode alterar a identidade visual global.
         * Salva somente na linha do próprio tenant.
         */
        if ($tenantId > 0) {

            $logoTouched = false;
            $tenantLogo = $tenantLogoOld;

            if ($resetTenantLogo) {
                $tenantLogo = '';
                $logoTouched = true;

            } elseif ($hasDarkUpload) {
                $tenantLogo = $dark;
                $logoTouched = true;

            } elseif ($hasLightUpload) {
                $tenantLogo = $light;
                $logoTouched = true;
            }

            if ($logoTouched) {
                $stUpdateTenantLogo = panelDb()->prepare(
                    "UPDATE white_label_tenants
                     SET logo=:logo
                     WHERE id=:id"
                );

                $stUpdateTenantLogo->execute([
                    ':logo' => $tenantLogo,
                    ':id'   => $tenantId,
                ]);
            }

            /*
             * TENANT_STYLE_SETTINGS_SCOPED_V1
             * Todas as demais configurações de estilo também
             * pertencem somente ao tenant atual.
             */
            panelSaveSettings([
                'style.show_branding' => ((string)($_POST['show_branding'] ?? '1') === '1') ? '1' : '0',
                'style.auth_bg_dark' => $hex((string)($_POST['auth_bg_dark'] ?? '#0D0F14'), '#0D0F14'),
                'style.auth_bg_light' => $hex((string)($_POST['auth_bg_light'] ?? '#FFFFFF'), '#FFFFFF'),
                'style.light_sidebar' => $sidebar,
            ]);

            settingsOut([
                'ok'      => true,
                'message' => 'Identidade visual salva exclusivamente neste painel.',
                'reload'  => true
            ]);
        }

        /*
         * MASTER:
         * continua usando as configurações globais normalmente.
         */
        panelSaveSettings([
            'style.show_branding' => ((string)($_POST['show_branding'] ?? '1') === '1') ? '1' : '0',
            'style.logo_dark' => $dark,
            'style.logo_light' => $light,
            'style.auth_bg_dark' => $hex((string)($_POST['auth_bg_dark'] ?? '#0D0F14'), '#0D0F14'),
            'style.auth_bg_light' => $hex((string)($_POST['auth_bg_light'] ?? '#FFFFFF'), '#FFFFFF'),
            'style.light_sidebar' => $sidebar,
        ]);

        settingsOut([
            'ok'      => true,
            'message' => 'Identidade visual salva. A nova logo já será usada no menu e no próximo login.',
            'reload'  => true
        ]);
    }

    throw new InvalidArgumentException('Ação inválida.');
} catch (Throwable $e) {
    $status = $e instanceof InvalidArgumentException ? 422 : 400;
    settingsOut(['ok'=>false,'error'=>$e->getMessage()], $status);
}
