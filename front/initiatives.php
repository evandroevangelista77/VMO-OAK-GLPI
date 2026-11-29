<?php

use GlpiPlugin\Vmo\Access;
use GlpiPlugin\Vmo\Db;
use GlpiPlugin\Vmo\GroupView;
use GlpiPlugin\Vmo\Initiative;
use GlpiPlugin\Vmo\Menu;

Session::checkLoginUser();
if (!Access::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$e = fn ($v) => Menu::e($v);
$q = trim((string) ($_GET['q'] ?? ''));
$status = isset(Initiative::STATUSES[$_GET['status'] ?? '']) ? $_GET['status'] : '';
$health = isset(Menu::HEALTH[$_GET['health'] ?? '']) ? $_GET['health'] : '';
$manager = (int) ($_GET['manager'] ?? 0);
$late = !empty($_GET['late']);
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50; // RNF13: paginação padrão 50
$view = ($_GET['view'] ?? 'grupos') === 'lista' ? 'lista' : 'grupos';

$where = [];
if ($status) {
    $where['status'] = $status;
}
if ($manager) {
    $where['users_id_manager'] = $manager;
}
$rows = Access::visibleInitiatives($where);
if ($q !== '') {
    $rows = array_filter($rows, fn ($r) => stripos($r['code'] . ' ' . $r['name'] . ' ' . $r['description'], $q) !== false);
}
$metrics = Initiative::metricsFor($rows, null, Access::canFinance());
if ($health) {
    $rows = array_filter($rows, fn ($r) => $metrics[(int) $r['id']]['health'] === $health);
}
if ($late) {
    $rows = array_filter($rows, fn ($r) => ($metrics[(int) $r['id']]['delay'] ?? 0) > 0);
}
// ordenação estável: código, depois id
uasort($rows, fn ($a, $b) => [$a['code'], $a['id']] <=> [$b['code'], $b['id']]);
$total = count($rows);
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$slice = array_slice($rows, ($page - 1) * $perPage, $perPage, true);

/** Score de priorização (0–100) em pílula colorida pela faixa; renúncia marcada em vermelho. */
$scoreHtml = function (array $r) use ($e): string {
    $sc = Initiative::score($r);
    if ($r['waiver'] !== null && $r['waiver'] !== '') {
        return "<span class='vmo-scp' style='--c:#ef4444' title='Filtro de renúncia com resposta Sim'><i class='ti ti-ban'></i><small>renúncia</small></span>";
    }
    if ($sc === null) {
        return "<span class='vmo-scp none' title='Notas de priorização incompletas (aba Estratégia)'>—<small>sem notas</small></span>";
    }
    $band = Initiative::scoreBand($sc);
    $c = ['Alta' => '#22c55e', 'Média' => '#f59e0b', 'Baixa' => '#ef4444'][$band];
    return "<span class='vmo-scp' style='--c:$c' title='Score de priorização · prioridade " . $e($band) . "'><b>" . number_format($sc, 0, ',', '') . "</b><small>" . $e($band) . "</small></span>";
};
Menu::header('Iniciativas', 'initiatives');
// subtítulo: deixa claro, de cara, como o portfólio se divide (perspectivas cadastradas em Configuração)
$perspNames = array_map(fn ($pc) => $pc['name'], Db::rows('catalogs', ['kind' => 'perspective', 'is_active' => 1] + Access::entityCriteria(Db::t('catalogs')), ['code ASC']));
$perspTxt = $perspNames ? (count($perspNames) > 1 ? implode(', ', array_slice($perspNames, 0, -1)) . ' e ' . end($perspNames) : $perspNames[0]) : '';
$sub = $perspTxt !== ''
    ? 'Iniciativas separadas por perspectiva estratégica: ' . $perspTxt . '. A perspectiva de cada uma é definida na aba Estratégia; as que não têm ficam em "Sem perspectiva".'
    : 'Iniciativas separadas por perspectiva estratégica. Nenhuma perspectiva cadastrada ainda: cadastre em Configuração → Perspectivas.';
echo Menu::title('Portfólio de iniciativas', $sub . ' Os totais consideram o seu acesso (entidade, confidencialidade e perfil).',
    Access::canCreate() ? Menu::button('Nova iniciativa', Menu::url('/front/initiative.php?id=0')) : '');

echo "<form method='get' class='card card-body mb-3 d-flex flex-row flex-wrap gap-2 align-items-end'>"
    . "<div class='flex-grow-1' style='min-width:220px'><label class='form-label mb-1'>Buscar</label><input class='form-control' type='search' name='q' value='" . $e($q) . "' placeholder='Código, título ou descrição'></div>"
    . "<div><label class='form-label mb-1'>Situação</label>" . Menu::select('status', array_map(fn ($s) => $s[0], Initiative::STATUSES), $status, '', true) . "</div>"
    . "<div><label class='form-label mb-1'>Saúde</label>" . Menu::select('health', array_map(fn ($s) => $s[0], Menu::HEALTH), $health, '', true) . "</div>"
    . "<div><label class='form-label mb-1'>Gestor</label>" . Menu::userSelect('manager', $manager) . "</div>"
    . "<div class='form-check mb-2'><input class='form-check-input' type='checkbox' name='late' value='1' id='late'" . ($late ? ' checked' : '') . "><label class='form-check-label' for='late'>Só atrasadas</label></div>"
    . "<button class='btn btn-primary'><i class='ti ti-search me-1'></i>Filtrar</button></form>";

$vq = $_GET;
$viewSwitch = "<div class='vg-view ms-auto'><a class='" . ($view === 'grupos' ? 'on' : '') . "' href='?" . $e(http_build_query(['view' => 'grupos'] + $vq)) . "'><i class='ti ti-layout-rows me-1'></i>Tabela agrupada</a>"
    . "<a class='" . ($view === 'lista' ? 'on' : '') . "' href='?" . $e(http_build_query(['view' => 'lista'] + $vq)) . "'><i class='ti ti-list me-1'></i>Lista</a></div>";
if ($view === 'grupos') {
    // grupos por perspectiva estratégica (o "pilar"); sem perspectiva por último
    $persp = [];
    foreach (Db::rows('catalogs', ['kind' => 'perspective', 'is_active' => 1], ['code ASC']) as $i => $pc) {
        $persp[(int) $pc['id']] = [$pc['name'], GroupView::PALETTE[$i % count(GroupView::PALETTE)]];
    }
    $persp[0] = ['Sem perspectiva', '#94a3b8'];
    $groups = [];
    foreach ($slice as $id => $r) {
        $key = isset($persp[(int) $r['catalogs_id_perspective']]) ? (int) $r['catalogs_id_perspective'] : 0;
        $groups[$key][$id] = $r;
    }
    uksort($groups, fn ($a, $b) => ($a === 0) <=> ($b === 0) ?: $a <=> $b);
    echo "<div class='card vg-card'><div class='card-header'><h3 class='card-title'>$total iniciativa(s)</h3>$viewSwitch</div><div class='card-body'><div class='vg-table vg-ini'>";
    if (!$groups) {
        echo "<div class='card card-body text-center text-secondary'>Nenhuma iniciativa com esses filtros" . (Access::canCreate() ? '. Crie a primeira em "Nova iniciativa".' : '.') . "</div>";
    }
    foreach ($groups as $key => $list) {
        [$title, $color] = $persp[$key];
        echo "<section class='vg-grp' style='--g:" . $e($color) . "'>" . GroupView::groupHead($title, count($list), ['Resp.', 'Situação', 'Score', 'Progresso', 'Prazo', 'Tarefas']) . "<div class='vg-grp-body'>";
        foreach ($list as $id => $r) {
            $m = $metrics[$id];
            $scoreCell = $scoreHtml($r);
            $end = $r['forecast_end'] ?: $r['planned_end'];
            $lateRow = ($m['delay'] ?? 0) > 0 || ($end && $end < Db::today() && in_array($r['status'], ['approved', 'running', 'suspended'], true));
            $sub = [$e($r['code'])];
            if ($r['catalogs_id_objective']) {
                $sub[] = $e(\GlpiPlugin\Vmo\Catalog::name((int) $r['catalogs_id_objective']));
            }
            if ($r['band']) {
                $sub[] = 'Faixa ' . $e($r['band']);
            }
            echo "<div class='vg-item" . ($lateRow ? ' late' : '') . "'><div class='vg-row'>"
                . "<div class='vg-cell-name'><a href='" . $e(Menu::url('/front/initiative.php?id=' . $id)) . "'>" . $e($r['name']) . "</a>" . ($r['confidentiality'] ? " <i class='ti ti-lock text-secondary' title='Confidencial'></i>" : '')
                . "<small>" . implode(' · ', $sub) . ($m['stale'] ? ' · <span class="text-warning">desatualizada</span>' : '') . "</small></div>"
                . "<div>" . GroupView::avatar((int) ($r['users_id_manager'] ?: $r['users_id_sponsor'])) . "</div>"
                . GroupView::statusCell(preg_replace('/^\d+\.\s*/', '', Initiative::STATUSES[$r['status']][0]), Initiative::STATUSES[$r['status']][1])
                . "<div class='vg-cell-sc'>$scoreCell</div>"
                . "<div class='vg-cell-tl'>" . GroupView::bar($m['progress'], $color, 'Progresso da iniciativa') . "</div>"
                . "<div class='vg-cell-dl" . ($lateRow ? ' late' : '') . "' title='Término previsto'>" . $e(GroupView::shortDate($end)) . "</div>"
                . "<div class='vg-cell-n'>" . (int) $m['tasks'] . "</div></div></div>";
        }
        echo "</div></section>";
    }
    echo "</div>";
    if ($pages > 1) {
        $base = $_GET;
        echo "<div class='d-flex gap-2 justify-content-center mt-3'>";
        for ($i = 1; $i <= $pages; $i++) {
            $base['page'] = $i;
            echo "<a class='btn btn-sm " . ($i === $page ? 'btn-primary' : 'btn-outline-secondary') . "' href='?" . $e(http_build_query($base)) . "'>$i</a>";
        }
        echo "</div>";
    }
    echo "</div></div>";
    echo Menu::script('grupos.js');
    Html::footer();
    return;
}

echo "<div class='card'><div class='card-header'><h3 class='card-title'>$total iniciativa(s)</h3>$viewSwitch</div><div class='table-responsive'><table class='table table-vcenter card-table table-hover'>"
    . "<thead><tr><th>Código</th><th>Iniciativa</th><th>Situação</th><th class='text-center'>Score</th><th>Saúde</th><th style='min-width:120px'>Progresso</th><th>Atraso</th><th>Gestor</th><th>Término</th></tr></thead><tbody>";
foreach ($slice as $id => $r) {
    $m = $metrics[$id];
    $prog = $m['progress'];
    echo "<tr><td class='text-nowrap'><a href='" . $e(Menu::url('/front/initiative.php?id=' . $id)) . "'>" . $e($r['code']) . "</a>" . ($r['confidentiality'] ? " <i class='ti ti-lock text-secondary' title='Confidencial'></i>" : '') . "</td>"
        . "<td><a href='" . $e(Menu::url('/front/initiative.php?id=' . $id)) . "' class='fw-bold text-reset'>" . $e($r['name']) . "</a>"
        . ($m['stale'] ? " <span class='badge bg-warning-lt' title='Sem atualização além da cadência'>desatualizada</span>" : '') . "</td>"
        . "<td>" . Initiative::statusBadge($r['status']) . "</td><td class='text-center'>" . $scoreHtml($r) . "</td><td>" . Menu::healthBadge($m['health']) . "</td>"
        . "<td>" . ($prog === null ? "<span class='vmo-muted'>sem dado</span>" : "<div class='vmo-bar'><span style='width:" . min(100, $prog) . "%'></span></div><small>" . number_format($prog, 1, ',', '.') . "%</small>") . "</td>"
        . "<td>" . ($m['delay'] === null ? "<span class='vmo-muted'>—</span>" : $m['delay'] . ' d.ú.') . "</td>"
        . "<td>" . $e(Db::userName((int) $r['users_id_manager'])) . "</td><td>" . $e(Menu::date($r['forecast_end'] ?: $r['planned_end'])) . "</td></tr>";
}
if (!$slice) {
    echo "<tr><td colspan='9' class='text-center text-secondary py-4'>Nenhuma iniciativa com esses filtros" . (Access::canCreate() ? '. Crie a primeira em "Nova iniciativa".' : '.') . "</td></tr>";
}
echo "</tbody></table></div>";
if ($pages > 1) {
    $base = $_GET;
    echo "<div class='card-footer d-flex gap-2 justify-content-center'>";
    for ($i = 1; $i <= $pages; $i++) {
        $base['page'] = $i;
        echo "<a class='btn btn-sm " . ($i === $page ? 'btn-primary' : 'btn-outline-secondary') . "' href='?" . $e(http_build_query($base)) . "'>$i</a>";
    }
    echo "</div>";
}
echo "</div>";
Html::footer();
