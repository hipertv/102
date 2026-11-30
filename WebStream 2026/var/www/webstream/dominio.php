<?php
declare(strict_types=1);
$pageTitle = 'Configurações de Domínio do Painel';
$activeMenu = 'dominio_unico';
$pageStyles = ['assets/css/settings.css?v=20260831-r30','assets/css/domain-settings.css?v=20260831-r30'];
$pageScripts = ['assets/js/settings.js?v=20260831-r31','assets/js/domain-settings.js?v=20260831-r30'];
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/settings.php';
panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) { http_response_code(403); exit('Somente o Super Admin pode alterar o domínio do painel.'); }

$instruction = panelDomainInstruction();
$currentHost = panelRequestHost();
$customHost = (string)$instruction['custom_host'];
$originHost = (string)$instruction['origin_host'];
$recordType = (string)$instruction['record_type'];
$recordValue = (string)$instruction['record_value'];
$lastStatus = panelSetting('domain.last_test_status', '');
$lastDetail = panelSetting('domain.last_test_detail', '');
$lastAt = panelSetting('domain.last_test_at', '');
require __DIR__ . '/includes/header.php';
?>
<section class="settings-page domain-settings-page" data-settings-page>
  <form class="settings-card" data-settings-form action="configuracoes_api.php" method="post">
    <input type="hidden" name="_csrf" value="<?=panelE(panelCsrfToken())?>">
    <input type="hidden" name="action" value="save_domain">

    <div class="domain-warning">Você precisa configurar o DNS no seu provedor (ex.: Cloudflare) antes de usar o domínio personalizado.</div>
    <div class="domain-warning">Não altere o DNS do servidor XUIONE. Este domínio é somente para acesso ao painel.</div>

    <div class="settings-row" data-settings-keywords="dominio subdominio painel">
      <label>Domínio ou Subdomínio para Acessar o Painel</label>
      <div class="settings-control">
        <input type="text" name="custom_host" value="<?=panelE($customHost)?>" placeholder="painel.seudominio.com" autocomplete="off">
        <div class="settings-info">Digite somente o domínio ou subdomínio, sem <b>http://</b> e sem caminho.</div>
        <small>Endereço atual desta instalação: <strong><?=panelE($currentHost !== '' ? $currentHost : 'não identificado')?></strong></small>
      </div>
    </div>

    <div class="settings-row" data-settings-keywords="dns cname apontamento cloudflare registro">
      <label>Registro DNS</label>
      <div class="settings-control">
        <div class="dns-instruction-card">
          <div class="dns-instruction-title"><i class="fa-solid fa-cloud"></i> Dados reais para apontamento</div>
          <p>Crie este registro no Cloudflare ou no seu provedor DNS:</p>
          <div class="dns-grid">
            <div><span>Tipo</span><strong id="dnsType"><?=panelE($recordType)?></strong></div>
            <div><span>Nome</span><strong id="dnsName"><?=panelE($customHost !== '' ? $customHost : 'preencha o domínio acima')?></strong><button type="button" class="copy-mini" data-copy-target="dnsName"><i class="fa-regular fa-copy"></i> Copiar</button></div>
            <div><span>Valor / Destino</span><strong id="dnsValue"><?=panelE($recordValue !== '' ? $recordValue : 'não identificado')?></strong><button type="button" class="copy-mini" data-copy-target="dnsValue"><i class="fa-regular fa-copy"></i> Copiar</button></div>
            <div><span>Proxy</span><strong>Ativo / Ligado</strong></div>
          </div>
          <?php if ($originHost === ''): ?><div class="settings-warning">Não foi possível identificar automaticamente o host canônico. Abra esta página pelo endereço principal do painel e salve novamente.</div><?php endif; ?>
        </div>
      </div>
    </div>

    <div class="settings-row" data-settings-keywords="teste acessibilidade dns">
      <label>Acessibilidade do Domínio</label>
      <div class="settings-control">
        <button type="button" class="domain-test-btn" id="testDomainBtn"><i class="fa-solid fa-globe"></i> Testar Domínio</button>
        <div id="domainTestResult" class="domain-test-result <?= $lastStatus === 'ok' ? 'ok' : ($lastStatus === 'error' ? 'error' : '') ?>" <?= $lastStatus===''?'style="display:none"':'' ?>>
          <?=panelE($lastDetail)?>
        </div>
        <?php if ($lastAt !== ''): ?><small id="domainLastTest">Última verificação: <?=panelE(date('d/m/Y, H:i:s', strtotime($lastAt)))?></small><?php else: ?><small id="domainLastTest"></small><?php endif; ?>
      </div>
    </div>

    <div class="settings-actions domain-actions">
      <button type="button" class="btn-danger-soft" id="clearDomainBtn">Limpar Domínio</button>
      <button type="reset" class="btn-secondary">Descartar</button>
      <button type="submit" class="btn-primary"><i class="fa-regular fa-floppy-disk"></i> Salvar</button>
    </div>
  </form>
</section>
<script src="assets/js/domain-active.js?r22=1"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
