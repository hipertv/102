<?php
declare(strict_types=1);

require_once __DIR__ . '/panel_db.php';

/**
 * R29 - Configurações globais do painel.
 * Estas configurações pertencem à instalação e são administradas somente
 * pelo Super Admin. Não são vinculadas a uma árvore específica.
 */
function panelEnsureSettingsSchema(): void
{
    static $done = false;
    if ($done) return;

    $db = panelDb();
    $db->exec("CREATE TABLE IF NOT EXISTS panel_settings (
        setting_key TEXT PRIMARY KEY,
        setting_value TEXT NOT NULL DEFAULT '',
        updated_at TEXT NOT NULL
    )");
    $done = true;
}

function panelSettingDefaults(): array
{
    return [
        // Geral. A assinatura mensal do painel fica propositalmente fora da R29.
        'general.name' => 'WebStream',
        'general.telegram_url' => '',
        'general.whatsapp_url' => '',
        'general.tickets_enabled' => '1',
        'general.currency' => 'BRL',
        'general.language' => 'pt-BR',
        'general.timezone' => 'America/Sao_Paulo',
        'general.login_popup_enabled' => '0',
        'general.login_popup_html' => '',

        // Domínio principal do painel. O origin_host é o endereço canônico
        // para o qual o cliente deve apontar o CNAME no Cloudflare.
        'domain.origin_host' => '',
        'domain.custom_host' => '',
        'domain.last_test_at' => '',
        'domain.last_test_status' => '',
        'domain.last_test_detail' => '',

        // Identidade visual global do painel.
        'style.show_branding' => '1',
        'style.logo_dark' => 'assets/img/webstream-mark.svg',
        'style.logo_light' => 'assets/img/webstream-mark.svg',
        'style.auth_bg_dark' => '#0D0F14',
        'style.auth_bg_light' => '#FFFFFF',
        'style.light_sidebar' => 'dark',
        // Conteúdo público de login: cada painel salva suas próprias preferências.
        'style.brand_name_customized' => '0',
        'style.login_rocket_enabled' => '1',
        'style.login_tagline' => 'Soluções inteligentes',
        'style.login_title' => '',
        'style.login_description' => 'Gerencie seus clientes, acompanhe resultados e organize seu negócio em um só lugar.',
        'style.login_access_title' => 'Acesso ao painel administrativo',
        'style.login_welcome_title' => 'Bem-vindo de volta!',
        'style.login_welcome_message' => 'Faça login para continuar',
        'style.login_feature_clients' => 'Gerenciamento de clientes',
        'style.login_feature_reports' => 'Relatórios e indicadores',
        'style.login_feature_security' => 'Acesso protegido',
        'style.login_feature_support' => 'Suporte organizado',
        'style.login_footer' => 'Acesso ao painel',
        'style.login_protection_text' => 'Acesso protegido ao painel',
        'style.login_roles_text' => 'Todos os níveis de revenda usam este mesmo login.',


        // Modo manutenção. Super Admin sempre permanece com acesso.
        'maintenance.enabled' => '0',
        'maintenance.message' => 'Aguarde a atualização.',

        // Clientes.
        'clients.credential_format' => 'numeric',
        'clients.min_credential_length' => '9',
        'clients.max_random_length' => '20',
        'clients.delete_expired_clients_days' => '3',
        'clients.delete_expired_tests_days' => '3',
        'clients.trust_days_behavior' => 'add_original',
        'clients.allow_server_migration' => '1',
        'clients.allow_higher_connections_migration' => '1',
        'clients.expiry_at_2359' => '1',
        'clients.expiry_may_cross_month' => '0',
        'clients.ignore_plan_value_on_renew' => '0',
        'clients.randomize_password_on_migrate' => '1',
        'clients.disallowed_sequences' => '',
        'clients.chatbot_unlimited_tests' => '0',

        // Revendas. Defaults preservam regras já solicitadas anteriormente.
        'resellers.inactive_message' => 'SEU USUÁRIO FOI BLOQUEADO!',
        'resellers.min_create_credits' => '10',
        'resellers.min_transfer_credits' => '10',
        'resellers.min_test_credits' => '1',
        'resellers.allow_configure_connections' => '1',
        'resellers.allow_reduce_connections' => '0',
        'resellers.max_client_connections' => '2',
        'resellers.migration_charge_mode' => 'none',
        'resellers.require_password_symbol' => '1',
        'resellers.allow_login_zero_credits' => '1',
        'resellers.allow_test_zero_credits' => '0',
        'resellers.idle_minutes' => '30',
        'resellers.no_recharge_role_ids' => '[]',
        'resellers.require_client_expiry_after_monthly' => '1',
        'resellers.block_delete_days_before_monthly' => '0',
        'resellers.max_deletes_24h' => '0',
        'resellers.allow_inactive_login_with_monthly' => '0',
        'resellers.referral_enabled' => '1',
    ];
}

function panelGlobalSetting(string $key, ?string $fallback = null): string
{
    panelEnsureSettingsSchema();
    $st = panelDb()->prepare('SELECT setting_value FROM panel_settings WHERE setting_key=:key LIMIT 1');
    $st->execute([':key' => $key]);
    $value = $st->fetchColumn();
    if ($value !== false) return (string)$value;

    $defaults = panelSettingDefaults();
    if (array_key_exists($key, $defaults)) return (string)$defaults[$key];
    return (string)($fallback ?? '');
}

function panelSettingBool(string $key, bool $fallback = false): bool
{
    $value = strtolower(trim(panelSetting($key, $fallback ? '1' : '0')));
    return in_array($value, ['1','true','yes','sim','on'], true);
}

function panelSettingInt(string $key, int $fallback = 0): int
{
    $value = panelSetting($key, (string)$fallback);
    return is_numeric($value) ? (int)$value : $fallback;
}

function panelGlobalSettingsByPrefix(string $prefix): array
{
    $defaults = panelSettingDefaults();
    $result = [];
    foreach ($defaults as $key => $value) {
        if (str_starts_with($key, $prefix . '.')) {
            $result[substr($key, strlen($prefix) + 1)] = panelGlobalSetting($key, (string)$value);
        }
    }
    return $result;
}

function panelGlobalSaveSettings(array $settings): void
{
    panelEnsureSettingsSchema();
    $db = panelDb();
    $st = $db->prepare("INSERT INTO panel_settings(setting_key,setting_value,updated_at)
        VALUES(:key,:value,:updated)
        ON CONFLICT(setting_key) DO UPDATE SET setting_value=excluded.setting_value,updated_at=excluded.updated_at");
    $now = date('Y-m-d H:i:s');
    // Respeita a transação do chamador (por exemplo, domínio + preferências).
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) $db->beginTransaction();
    try {
        foreach ($settings as $key => $value) {
            $st->execute([':key'=>(string)$key, ':value'=>(string)$value, ':updated'=>$now]);
        }
        if ($ownsTransaction) $db->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function panelSettingsSafeUrl(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    if (!filter_var($value, FILTER_VALIDATE_URL) || !preg_match('~^https?://~i', $value)) {
        throw new InvalidArgumentException('Informe uma URL válida começando com http:// ou https://.');
    }
    return substr($value, 0, 500);
}

function panelSettingsSanitizeRichHtml(string $html): string
{
    $html = trim($html);
    if ($html === '') return '';

    // Remove blocos executáveis antes de liberar o pequeno conjunto de tags.
    $html = preg_replace('~<(script|style|iframe|object|embed|svg|math)[^>]*>.*?</\\1>~is', '', $html) ?? '';
    $html = strip_tags($html, '<p><br><strong><b><em><i><u><s><ul><ol><li><a><div><span>');
    $html = preg_replace('/\\s+on[a-z]+\\s*=\\s*("[^"]*"|\'[^\']*\'|[^\\s>]+)/iu', '', $html) ?? '';
    $html = preg_replace('/\\s+(style|class|id)\\s*=\\s*("[^"]*"|\'[^\']*\'|[^\\s>]+)/iu', '', $html) ?? '';
    $html = preg_replace_callback('~<a\\s+([^>]*)>~i', static function(array $m): string {
        $attrs = (string)$m[1];
        $href = '';
        if (preg_match('~href\\s*=\\s*["\']([^"\']+)["\']~i', $attrs, $hm)) {
            $candidate = trim((string)$hm[1]);
            if (preg_match('~^https?://~i', $candidate)) $href = $candidate;
        }
        if ($href === '') return '<a>';
        return '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" target="_blank" rel="noopener noreferrer">';
    }, $html) ?? '';

    return substr($html, 0, 20000);
}

function panelResellerRequiredTestCredits(): float
{
    if (panelSettingBool('resellers.allow_test_zero_credits', false)) return 0.0;
    return (float)max(1, panelSettingInt('resellers.min_test_credits', 1));
}

/**
 * Pop-up global: aparece somente para revendas e apenas uma vez por sessão de
 * login. Fechar não desativa a configuração; no próximo login ele volta.
 */
function panelGlobalLoginPopupForCurrentSession(array $user): ?array
{
    if ((string)($user['account_type'] ?? '') !== 'reseller') return null;
    if (!panelSettingBool('general.login_popup_enabled', false)) return null;

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (!empty($_SESSION['panel_global_login_popup_shown'])) return null;

    $html = panelSettingsSanitizeRichHtml(panelSetting('general.login_popup_html', ''));
    if (trim(strip_tags($html)) === '') return null;

    $_SESSION['panel_global_login_popup_shown'] = 1;
    return ['html' => $html];
}


/**
 * R30 - Domínio, identidade visual e manutenção.
 */
function panelRequestHost(): string
{
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    $host = preg_replace('/:\\d+$/', '', $host) ?? $host;
    return strtolower(trim($host, " .\t\n\r\0\x0B"));
}

function panelNormalizeHostname(string $value): string
{
    $value = trim($value);
    if ($value === '') return '';
    $value = preg_replace('~^https?://~i', '', $value) ?? $value;
    $value = preg_replace('~/.*$~', '', $value) ?? $value;
    $value = preg_replace('/:\\d+$/', '', $value) ?? $value;
    $value = trim($value, " .\t\n\r\0\x0B");
    if (function_exists('idn_to_ascii') && preg_match('/[^\\x20-\\x7E]/', $value)) {
        $ascii = @idn_to_ascii($value, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (is_string($ascii) && $ascii !== '') $value = $ascii;
    }
    $value = strtolower($value);
    if (strlen($value) > 253 || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $value)) {
        throw new InvalidArgumentException('Informe um domínio ou subdomínio válido, sem http:// e sem caminho.');
    }
    return $value;
}

function panelDomainOriginHost(): string
{
    $saved = trim(panelSetting('domain.origin_host', ''));
    if ($saved !== '') return $saved;
    return panelRequestHost();
}

function panelDomainCustomHost(): string
{
    return trim(panelSetting('domain.custom_host', ''));
}

function panelDomainInstruction(): array
{
    $origin = panelDomainOriginHost();
    $custom = panelDomainCustomHost();
    $serverIp = trim((string)($_SERVER['SERVER_ADDR'] ?? ''));
    return [
        'origin_host' => $origin,
        'custom_host' => $custom,
        'record_type' => filter_var($origin, FILTER_VALIDATE_IP) ? 'A' : 'CNAME',
        'record_name' => $custom,
        'record_value' => $origin !== '' ? $origin : $serverIp,
        'server_ip' => $serverIp,
    ];
}

function panelDomainDnsCheck(string $host): array
{
    $host = panelNormalizeHostname($host);
    $origin = panelDomainOriginHost();
    $records = [];
    $resolved = [];
    try {
        $dns = @dns_get_record($host, DNS_A | DNS_AAAA | DNS_CNAME);
        if (is_array($dns)) {
            foreach ($dns as $row) {
                $type = strtoupper((string)($row['type'] ?? ''));
                $value = (string)($row['target'] ?? $row['ip'] ?? $row['ipv6'] ?? '');
                if ($value === '') continue;
                $records[] = ['type'=>$type, 'value'=>rtrim(strtolower($value), '.')];
                $resolved[] = rtrim(strtolower($value), '.');
            }
        }
    } catch (Throwable $e) {}

    $originNorm = rtrim(strtolower($origin), '.');
    $match = $originNorm !== '' && in_array($originNorm, $resolved, true);
    if (!$match && $originNorm !== '' && filter_var($originNorm, FILTER_VALIDATE_IP)) {
        $match = in_array($originNorm, $resolved, true);
    }
    // Cloudflare pode ocultar/flattenar o CNAME. Nesse caso, DNS resolvendo já
    // é um bom sinal, mas mostramos a diferença sem inventar confirmação HTTP.
    $ok = $match || !empty($records);
    $detail = !$records
        ? 'Nenhum registro DNS público encontrado para este domínio.'
        : ($match ? 'O DNS aponta diretamente para o endereço canônico do painel.' : 'O domínio resolve no DNS. Se estiver usando proxy/flattening do Cloudflare, o CNAME pode não aparecer publicamente.');
    return ['ok'=>$ok,'match'=>$match,'records'=>$records,'detail'=>$detail];
}

function panelBrandingUploadDir(): string
{
    return dirname(__DIR__) . '/assets/uploads/branding';
}

/** Um único caminho de marca para o login e o painel, resolvido pelo host exato. */
function panelBrandName(): string
{
    $name = trim(panelSetting('general.name', 'WebStream'));
    $tenant = function_exists('whiteLabelTenantByHost') ? whiteLabelTenantByHost() : null;
    // Antes de editar o nome em Geral, preserva o nome cadastrado do White Label.
    if (is_array($tenant) && (int)($tenant['id'] ?? 0) > 0
        && !panelSettingBool('style.brand_name_customized', false)
        && ($name === '' || $name === 'WebStream')) {
        $name = trim((string)($tenant['name'] ?? ''));
    }
    return $name !== '' ? $name : 'WebStream';
}

function panelBrandLogoPath(string $theme = 'dark'): string
{
    /* WS_CONTENT_R6_PATCH: WebStream padrão; mantém logos personalizadas de tenants */
    $fallback = 'assets/img/ws-brand-default-r6.png';
    $tenant = function_exists('whiteLabelTenantByHost') ? whiteLabelTenantByHost() : null;
    if (is_array($tenant) && (int)($tenant['id'] ?? 0) > 0) {
        // Compatibilidade: o White Label existente compartilha uma logo nos dois temas.
        $value = trim((string)($tenant['logo'] ?? ''));
    } else {
        $key = $theme === 'light' ? 'style.logo_light' : 'style.logo_dark';
        $value = trim(panelSetting($key, $fallback));
    }
    $value = explode('?', explode('#', $value, 2)[0], 2)[0];
    if ($value === '' || str_contains($value, '..') || str_contains($value, '\\')
        || str_contains($value, ':') || str_starts_with($value, '//')
        || !preg_match('~^/?assets/[a-zA-Z0-9_./-]+\.(?:svg|png|jpe?g|webp|gif|ico)$~iD', $value)) {
        return $fallback;
    }
    $relative = ltrim($value, '/');
    $absolute = realpath(dirname(__DIR__) . '/' . $relative);
    $root = realpath(dirname(__DIR__));
    if ($absolute === false || $root === false || !is_file($absolute)
        || !str_starts_with($absolute, $root . DIRECTORY_SEPARATOR)) {
        return $fallback;
    }
    return $relative;
}

function panelBrandLogoUrl(string $theme = 'dark'): string
{
    $value = panelBrandLogoPath($theme);
    $absolute = dirname(__DIR__) . '/' . $value;
    $version = is_file($absolute)
        ? (string)filemtime($absolute) . '-' . (string)filesize($absolute)
        : '1';
    return $value . '?v=' . rawurlencode($version);
}

function panelBrandLogoExists(string $theme = 'dark'): bool
{
    return is_file(dirname(__DIR__) . '/' . panelBrandLogoPath($theme));
}

/** Plain text only: no owner-supplied markup is rendered on the public login. */
function panelLoginAppearanceInput(array $input): array
{
    $fields = [
        'login_tagline' => 100,
        'login_title' => 160,
        'login_description' => 600,
        'login_access_title' => 120,
        'login_welcome_title' => 120,
        'login_welcome_message' => 200,
        'login_feature_clients' => 100,
        'login_feature_reports' => 100,
        'login_feature_security' => 100,
        'login_feature_support' => 100,
        'login_footer' => 160,
        'login_protection_text' => 160,
        'login_roles_text' => 250,
    ];
    $values = [];
    foreach ($fields as $field => $limit) {
        if (!array_key_exists($field, $input) || !is_string($input[$field])) {
            throw new InvalidArgumentException('Preencha os campos de apresentação da tela de login.');
        }
        $value = trim(str_replace(["\r\n", "\r"], "\n", $input[$field]));
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : preg_match_all('/./us', $value);
        if ($length === false) {
            throw new InvalidArgumentException('Um dos textos de login contém caracteres inválidos.');
        }
        if ($length > $limit) {
            throw new InvalidArgumentException('Um dos textos de login excede o tamanho permitido.');
        }
        $values['style.' . $field] = $value;
    }
    $rocket = $input['login_rocket_enabled'] ?? '0';
    if (!is_string($rocket) || !in_array($rocket, ['0', '1'], true)) {
        throw new InvalidArgumentException('Escolha se o foguete deve aparecer no login.');
    }
    $values['style.login_rocket_enabled'] = $rocket;
    return $values;
}

function panelLoginAppearance(): array
{
    $result = [];
    foreach (panelSettingDefaults() as $key => $default) {
        if (str_starts_with($key, 'style.login_')) {
            $result[substr($key, 6)] = panelSetting($key, $default);
        }
    }
    return $result;
}

function panelBrandAuthBackground(string $theme = 'dark'): string
{
    $key = $theme === 'light' ? 'style.auth_bg_light' : 'style.auth_bg_dark';
    $fallback = $theme === 'light' ? '#FFFFFF' : '#0D0F14';
    $value = strtoupper(trim(panelSetting($key, $fallback)));
    return preg_match('/^#[0-9A-F]{6}$/', $value) ? $value : $fallback;
}

function panelBrandShowBranding(): bool
{
    return panelSettingBool('style.show_branding', true);
}

function panelMaintenanceEnabled(): bool
{
    return panelSettingBool('maintenance.enabled', false);
}

function panelMaintenanceMessage(): string
{
    $message = trim(panelSetting('maintenance.message', 'Aguarde a atualização.'));
    return $message !== '' ? substr($message, 0, 1000) : 'Aguarde a atualização.';
}


/*
 * ============================================================
 * TENANT_SCOPED_SETTINGS_V1
 * ISOLAMENTO CENTRAL DE CONFIGURAÇÕES POR TENANT
 *
 * Master:
 *      usa as chaves globais originais.
 *
 * White Label:
 *      usa:
 *      __tenant.<ID>.<chave>
 *
 * Exemplos:
 *      __tenant.1.maintenance.enabled
 *      __tenant.4.clients.credential_format
 *      __tenant.8.resellers.min_create_credits
 *
 * Nenhuma alteração de um tenant modifica outro tenant.
 * ============================================================
 */

function panelSettingsTenantId(): int
{
    try {
        if (function_exists('whiteLabelCurrentTenantId')) {
            return (int)whiteLabelCurrentTenantId();
        }

        if (function_exists('currentTenantId')) {
            return (int)currentTenantId();
        }
    } catch (Throwable $e) {
    }

    return 0;
}

function panelTenantSettingStorageKey(int $tenantId, string $key): string
{
    return '__tenant.' . $tenantId . '.' . ltrim($key, '.');
}

/**
 * Leitura universal.
 *
 * Master lê configuração global.
 * Tenant lê somente sua configuração.
 *
 * Se for uma chave nova que o tenant ainda não possui,
 * faz uma cópia inicial do valor global e dali em diante
 * passa a ser completamente independente.
 */
function panelSetting(string $key, $default = '')
{
    $tenantId = panelSettingsTenantId();

    if ($tenantId === 0) {
        return panelGlobalSetting($key, $default);
    }

    if ($tenantId < 0) {
        $defaults = panelSettingDefaults();
        return array_key_exists($key, $defaults)
            ? (string)$defaults[$key]
            : (string)$default;
    }

    $tenantKey = panelTenantSettingStorageKey($tenantId, $key);

    $missing = '__WEBSTREAM_TENANT_SETTING_MISSING_54DB7CF1__';

    $value = panelGlobalSetting($tenantKey, $missing);

    if ($value !== $missing) {
        return $value;
    }

    /*
     * Primeira leitura:
     * cria um snapshot para o tenant.
     *
     * Mudanças posteriores do Master não propagam.
     */
    /*
     * ISOLAMENTO RÍGIDO:
     * tenant sem configuração própria NÃO herda valor global.
     * Usa o padrão original do sistema ou o fallback da função.
     */
    $defaults = panelSettingDefaults();

    $initial = array_key_exists($key, $defaults)
        ? (string)$defaults[$key]
        : (string)$default;

    panelGlobalSaveSettings([
        $tenantKey => $initial
    ]);

    return $initial;
}

/**
 * Escrita universal.
 *
 * Qualquer tela que já utilize panelSaveSettings()
 * passa automaticamente a salvar por tenant.
 */
function panelSaveSettings(array $settings): void
{
    $tenantId = panelSettingsTenantId();

    if ($tenantId === 0) {
        panelGlobalSaveSettings($settings);
        return;
    }

    if ($tenantId < 0) {
        throw new RuntimeException('Host sem tenant válido não pode alterar configurações.');
    }

    $scoped = [];

    foreach ($settings as $key => $value) {
        $key = (string)$key;

        /*
         * Proteção contra prefixar duas vezes.
         */
        if (str_starts_with($key, '__tenant.')) {
            if (!str_starts_with($key, '__tenant.' . $tenantId . '.')) {
                throw new InvalidArgumentException('Não é permitido alterar configurações de outro painel.');
            }
            $scoped[$key] = $value;
            continue;
        }

        $scoped[
            panelTenantSettingStorageKey($tenantId, $key)
        ] = $value;
    }

    panelGlobalSaveSettings($scoped);
}

/**
 * Leitura das páginas de configuração.
 *
 * Exemplo:
 * panelSettingsByPrefix('maintenance')
 *
 * continuará entregando:
 * [
 *   'enabled' => ...,
 *   'message' => ...
 * ]
 *
 * porém com valores exclusivos do tenant.
 */
function panelSettingsByPrefix(string $prefix): array
{
    $base = panelGlobalSettingsByPrefix($prefix);

    $tenantId = panelSettingsTenantId();

    if ($tenantId === 0) {
        return $base;
    }

    if ($tenantId < 0) {
        $safe = [];
        foreach ($base as $key => $value) {
            $safe[$key] = $value;
        }
        return $safe;
    }

    $prefix = trim($prefix, '.');
    $result = [];

    foreach ($base as $key => $value) {
        $arrayKey = (string)$key;

        if (
            $prefix !== '' &&
            str_starts_with($arrayKey, $prefix . '.')
        ) {
            $fullKey = $arrayKey;
        } else {
            $fullKey = $prefix !== ''
                ? $prefix . '.' . $arrayKey
                : $arrayKey;
        }

        $result[$key] = panelSetting($fullKey, $value);
    }

    return $result;
}

