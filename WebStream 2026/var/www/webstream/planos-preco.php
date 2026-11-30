<?php
declare(strict_types=1);

$pageTitle = 'Planos (Preço)';
$activeMenu = 'planos_preco';

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/panel_db.php';

panelStartSession();
$authUser = panelRequireLogin();
if (!panelIsSuperAdmin($authUser)) {
    http_response_code(403);
    exit('Você não tem permissão para acessar Planos (Preço).');
}

$db = panelDb();
$csrf = panelCsrfToken();
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$where = ['p.is_test = 0'];
$params = [];
if ($search !== '') {
    $where[] = '(p.name LIKE :q OR s.name LIKE :q)';
    $params[':q'] = '%' . $search . '%';
}
$whereSql = implode(' AND ', $where);

$countSt = $db->prepare(
    'SELECT COUNT(*) FROM plans p INNER JOIN servers s ON s.id=p.server_id WHERE ' . $whereSql
);
$countSt->execute($params);
$total = (int)$countSt->fetchColumn();
$pages = max(1, (int)ceil(max(1, $total) / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$st = $db->prepare(
    'SELECT p.id,p.server_id,p.name,p.price,p.my_price,p.credits,p.duration_value,p.duration_unit,p.status,
            s.name AS server_name
     FROM plans p
     INNER JOIN servers s ON s.id=p.server_id
     WHERE ' . $whereSql . '
     ORDER BY s.sort_order ASC,p.sort_order ASC,p.id ASC
     LIMIT :limit OFFSET :offset'
);
foreach ($params as $k => $v) $st->bindValue($k, $v, PDO::PARAM_STR);
$st->bindValue(':limit', $perPage, PDO::PARAM_INT);
$st->bindValue(':offset', $offset, PDO::PARAM_INT);
$st->execute();
$plans = $st->fetchAll();

function planPriceDurationLabel(int $value, string $unit): string {
    $map = [
        'minutes'=>['Minuto','Minutos'], 'hours'=>['Hora','Horas'], 'days'=>['Dia','Dias'],
        'months'=>['Mês','Meses'], 'years'=>['Ano','Anos']
    ];
    $labels = $map[$unit] ?? [$unit,$unit];
    return $value . ' ' . ($value === 1 ? $labels[0] : $labels[1]);
}

require __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="assets/css/plan-prices.css?r22=1">
<section class="plan-price-page" data-csrf="<?= panelE($csrf) ?>">
    <div class="plan-price-card">
        <form method="get" class="plan-price-toolbar">
            <div class="plan-price-search">
                <i class="fa-solid fa-magnifying-glass"></i>
                <input type="search" name="q" value="<?= panelE($search) ?>" placeholder="Pesquisar">
            </div>
            <?php if ($search !== ''): ?>
                <a class="btn-clear-search" href="planos-preco.php"><i class="fa-solid fa-xmark"></i> Limpar</a>
            <?php endif; ?>
        </form>

        <div class="plan-price-pagination top">
            <span><?= $total > 0 ? (($page-1)*$perPage+1) : 0 ?> até <?= min($page*$perPage,$total) ?> de <?= $total ?></span>
            <div>
                <?php if ($page > 1): ?><a href="?q=<?= urlencode($search) ?>&page=<?= $page-1 ?>">‹</a><?php endif; ?>
                <b><?= $page ?></b>
                <?php if ($page < $pages): ?><a href="?q=<?= urlencode($search) ?>&page=<?= $page+1 ?>">›</a><?php endif; ?>
            </div>
        </div>

        <div class="plan-price-table-wrap">
            <table class="plan-price-table">
                <thead><tr>
                    <th>Servidor</th><th>Plano</th><th>Valor do Plano</th><th>Meu Preço</th><th>Créditos</th><th>Duração</th><th>Ações</th>
                </tr></thead>
                <tbody>
                <?php if (!$plans): ?>
                    <tr><td colspan="7" class="empty">Nenhum plano comercial encontrado.</td></tr>
                <?php endif; ?>
                <?php foreach ($plans as $plan): ?>
                    <tr>
                        <td data-label="Servidor"><?= panelE((string)$plan['server_name']) ?></td>
                        <td data-label="Plano"><strong class="plan-name"><?= panelE((string)$plan['name']) ?></strong></td>
                        <td data-label="Valor do Plano">R$ <?= number_format((float)$plan['price'],2,',','.') ?></td>
                        <td data-label="Meu Preço" class="my-price-cell">
                            <?= $plan['my_price'] === null || $plan['my_price'] === '' ? '-' : 'R$ ' . number_format((float)$plan['my_price'],2,',','.') ?>
                        </td>
                        <td data-label="Créditos"><?= (int)$plan['credits'] ?></td>
                        <td data-label="Duração"><?= panelE(planPriceDurationLabel((int)$plan['duration_value'],(string)$plan['duration_unit'])) ?></td>
                        <td data-label="Ações">
                            <button class="edit-plan-price" type="button"
                                data-id="<?= (int)$plan['id'] ?>"
                                data-server="<?= panelE((string)$plan['server_name']) ?>"
                                data-plan="<?= panelE((string)$plan['name']) ?>"
                                data-base="<?= panelE(number_format((float)$plan['price'],2,'.','')) ?>"
                                data-price="<?= $plan['my_price'] === null || $plan['my_price'] === '' ? '' : panelE(number_format((float)$plan['my_price'],2,'.','')) ?>">
                                Editar
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<div class="plan-price-modal" id="planPriceModal" hidden>
    <div class="plan-price-backdrop" data-close-price></div>
    <div class="plan-price-dialog" role="dialog" aria-modal="true" aria-labelledby="planPriceTitle">
        <div class="plan-price-modal-head">
            <div><h2 id="planPriceTitle">Editar preço do plano</h2><p>Altere somente o preço comercial deste plano.</p></div>
            <button type="button" data-close-price aria-label="Fechar"><i class="fa-solid fa-xmark"></i></button>
        </div>
        <form id="planPriceForm">
            <input type="hidden" name="csrf" value="<?= panelE($csrf) ?>">
            <input type="hidden" name="action" value="save_price">
            <input type="hidden" name="id" id="planPriceId">
            <div class="read-row"><span>Servidor</span><strong id="planPriceServer"></strong></div>
            <div class="read-row"><span>Plano</span><strong id="planPriceName"></strong></div>
            <div class="read-row"><span>Valor configurado no plano</span><strong id="planBasePrice"></strong></div>
            <label>Meu preço <b>*</b></label>
            <div class="money-input"><span>R$</span><input id="planMyPrice" name="my_price" inputmode="decimal" autocomplete="off" placeholder="0,00" required></div>
            <p class="price-help">Este é o valor usado na criação e renovação de clientes. O restante do plano não será alterado.</p>
            <div class="modal-actions"><button class="btn-cancel" type="button" data-close-price>Cancelar</button><button class="btn-save" type="submit"><i class="fa-solid fa-floppy-disk"></i> Salvar</button></div>
        </form>
    </div>
</div>
<script src="assets/js/plan-prices.js?r22=1"></script>
<?php require __DIR__ . '/includes/footer.php'; ?>
