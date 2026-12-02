<?php
/**
 * Regras do procedimento 2.059 (Gestão de Valor e Portfólio Estratégico): limite por gestor, checkpoint quinzenal completo,
 * aviso ao solicitante e Book mensal. Roda numa transação desfeita no fim (não deixa dados).
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php plugins/vmo/tests/procedimento.php
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
global $DB;

use GlpiPlugin\Vmo\{Access, BookMailer, Committee, Db, Initiative, KpiBook, KpiData, RuleException, Settings};

$user = new User(); $user->getFromDBbyName('glpi');
$auth = new Auth(); $auth->auth_succeded = true; $auth->user = $user;
Session::init($auth);
Session::changeActiveEntities(0, true);
$_SESSION['glpiactiveprofile'][Access::$rightname] = (int) (ProfileRight::getProfileRights($_SESSION['glpiactiveprofile']['id'], [Access::$rightname])[Access::$rightname] ?? 0);
$me = (int) $user->getID();
$fail = 0;
$ok = function (string $m, bool $c) use (&$fail) { echo ($c ? 'OK    ' : 'FALHA ') . $m . "\n"; $fail += $c ? 0 : 1; };

$DB->beginTransaction();
try {
    // gestor fictício só deste teste: outro usuário ativo, para não somar às iniciativas reais do glpi
    $mgr = (int) ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_users', 'WHERE' => ['is_active' => 1, 'is_deleted' => 0, 'NOT' => ['id' => $me]], 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current()['id'] ?? 0);
    $DB->update(Initiative::getTable(), ['users_id_manager' => $me], ['users_id_manager' => $mgr]);
    $mk = function (string $status, string $name) use ($mgr) {
        return Db::insert('initiatives', ['entities_id' => 0, 'code' => 'TST-' . mt_rand(1000, 9999), 'name' => $name, 'status' => $status, 'users_id_manager' => $mgr,
            'users_id_sponsor' => $mgr, 'users_id_author' => $mgr, 'confidentiality' => 0, 'version' => 1, 'date_creation' => Db::now(), 'date_mod' => Db::now()]);
    };

    // 1. limite de iniciativas em execução por gestor (sempre ativo)
    Settings::set(['wip_limit' => '3']);
    for ($i = 0; $i < 3; $i++) {
        $mk('running', "[TESTE] em execução $i");
    }
    $q = $mk('approved', '[TESTE] na fila');
    $msg = '';
    try {
        Initiative::transition($q, 'running');
    } catch (RuleException $e) {
        $msg = $e->getMessage();
    }
    $ok('4ª iniciativa do mesmo gestor é barrada (limite 3)', str_contains($msg, 'limite 3'));
    $ok('mensagem cita o gestor', str_contains($msg, 'gestor da iniciativa'));
    $ok('Committee::manager agrupa pelo gestor', Committee::manager(Initiative::load($q))[0] === 'u' . $mgr);
    $noMgr = Db::insert('initiatives', ['entities_id' => 0, 'code' => 'TST-NM', 'name' => '[TESTE] sem gestor', 'status' => 'approved', 'users_id_manager' => 0, 'users_id_sponsor' => $mgr,
        'users_id_author' => $mgr, 'confidentiality' => 0, 'version' => 1, 'date_creation' => Db::now(), 'date_mod' => Db::now()]);
    $msg = '';
    try {
        Initiative::transition($noMgr, 'running');
    } catch (RuleException $e) {
        $msg = $e->getMessage();
    }
    $ok('sem gestor não inicia', str_contains($msg, 'Defina o gestor'));

    // 2. checkpoint quinzenal com prazos, riscos e próximos passos com responsável
    $run = $mk('running', '[TESTE] checkpoint');
    $t = new Ticket();
    $tid = (int) $t->add(['name' => '[TESTE] chamado de origem', 'content' => 'teste', 'entities_id' => 0, '_users_id_requester' => $me]);
    Db::insert('item_links', ['initiatives_id' => $run, 'itemtype' => 'Ticket', 'items_id' => $tid, 'relation' => 'origin', 'users_id' => $me, 'date_creation' => Db::now()]);
    $before = countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $tid]);
    $cp = Committee::addCheckpoint($run, ['checkpoint_date' => Db::today(), 'progress' => '40', 'farol_declared' => 'yellow', 'forecast_end' => '2027-03-31',
        'advanced' => 'Marco 1 concluído', 'deadline_risk' => 'Marco 2 pode atrasar', 'risks' => 'Fornecedor atrasado: plano B', 'blocker' => 'Acesso ao ERP',
        'ns_action' => ['Liberar acesso', '', 'Validar escopo'], 'ns_user' => [$mgr, 0, $me], 'needs_committee' => '1', 'notify_requester' => '1']);
    $row = Db::row('checkpoints', $cp);
    $ok('grava previsão, marcos em risco e riscos', $row['forecast_end'] === '2027-03-31' && $row['deadline_risk'] !== null && $row['risks'] !== null);
    $steps = Committee::steps($row);
    $ok('próximos passos com responsável (linha vazia ignorada)', count($steps) === 2 && (int) $steps[0]['u'] === $mgr && (int) $steps[1]['u'] === $me);
    $ok('previsão vai para a iniciativa', Db::row('initiatives', $run)['forecast_end'] === '2027-03-31');
    $after = countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $tid]);
    $ok('solicitante informado: acompanhamento público no chamado de origem', $after === $before + 1);
    $fu = $DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $tid], 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();
    $ok('acompanhamento traz status, riscos e próximos passos', str_contains($fu['content'], '40%') && str_contains($fu['content'], 'Fornecedor') && str_contains($fu['content'], 'Liberar acesso') && !(int) $fu['is_private']);
    Committee::addCheckpoint($run, ['progress' => '45']);
    $ok('sem a marcação, não informa', countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $tid]) === $after);

    // 4. decisão de ajuste/reforço volta ao plano (6.5)
    $tasksBefore = countElementsInTable('glpi_plugin_vmo_tasks', ['initiatives_id' => $run, 'is_deleted' => 0]);
    $dec = Committee::addDecision(['initiatives_id' => $run, 'decision_kind' => 'reinforce', 'title' => 'Reforçar equipe com 1 analista', 'users_id_owner' => $mgr, 'due_date' => '2027-01-15']);
    $drow = Db::row('decisions', $dec);
    $task = Db::row('tasks', (int) $drow['tasks_id']);
    $ok('reforço cria tarefa no plano da iniciativa', $task && (int) $task['initiatives_id'] === $run && countElementsInTable('glpi_plugin_vmo_tasks', ['initiatives_id' => $run, 'is_deleted' => 0]) === $tasksBefore + 1);
    $ok('tarefa herda responsável e prazo da decisão', $task && (int) $task['users_id_responsible'] === $mgr && $task['planned_end'] === '2027-01-15' && str_contains($task['name'], 'Reforçar equipe'));
    $dec2 = Committee::addDecision(['initiatives_id' => $run, 'decision_kind' => 'follow', 'title' => 'Seguir']);
    $ok('"seguir" não cria tarefa', (int) Db::row('decisions', $dec2)['tasks_id'] === 0);

    // 5. resultado da mensuração ao solicitante e ao Comitê (6.6)
    $DB->update(Initiative::getTable(), ['status' => 'measuring', 'indicator' => 'Tempo de fechamento (dias)', 'baseline_value' => '30', 'target_value' => '10'], ['id' => $run]);
    $msg = '';
    try {
        Initiative::transition($run, 'closed');
    } catch (RuleException $e) {
        $msg = $e->getMessage();
    }
    $ok('encerrar sem resultado é barrado', str_contains($msg, 'valor alcançado'));
    $fuBefore = countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $tid]);
    $decBefore = countElementsInTable('glpi_plugin_vmo_decisions', ['initiatives_id' => $run]);
    Initiative::transition($run, 'closed', '', ['result_value' => '12', 'result_verdict' => 'partial', 'result_note' => 'Faltou integrar o ERP']);
    $closed = Db::row('initiatives', $run);
    $ok('encerra gravando o resultado', $closed['status'] === 'closed' && $closed['result_value'] === '12' && $closed['result_verdict'] === 'partial');
    $fu = $DB->request(['FROM' => 'glpi_itilfollowups', 'WHERE' => ['itemtype' => 'Ticket', 'items_id' => $tid], 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();
    $ok('resultado vai ao solicitante (acompanhamento no chamado)', countElementsInTable('glpi_itilfollowups', ['itemtype' => 'Ticket', 'items_id' => $tid]) === $fuBefore + 1 && str_contains($fu['content'], 'Alcançado: 12'));
    $cd = $DB->request(['FROM' => 'glpi_plugin_vmo_decisions', 'WHERE' => ['initiatives_id' => $run], 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();
    $ok('resultado vai ao Comitê (decisão em aberto para ciência)', countElementsInTable('glpi_plugin_vmo_decisions', ['initiatives_id' => $run]) === $decBefore + 1 && $cd['decision_kind'] === 'close' && !(int) $cd['is_done']);

    // 3. Book mensal
    [$from, $to, $month] = BookMailer::previousMonth('2026-12-02');
    $ok('mês anterior a 02/12/2026 = novembro', $from === '2026-11-01' && $to === '2026-11-30' && $month === '2026-11');
    [$from, $to] = BookMailer::previousMonth('2026-03-31');
    $ok('mês anterior a 31/03 = fevereiro inteiro', $from === '2026-02-01' && $to === '2026-02-28');
    $conf = Db::insert('initiatives', ['entities_id' => 0, 'code' => 'TST-CF', 'name' => '[TESTE] confidencial', 'status' => 'running', 'users_id_manager' => $mgr, 'users_id_sponsor' => $mgr,
        'users_id_author' => $mgr, 'confidentiality' => 1, 'version' => 1, 'date_creation' => Db::now(), 'date_mod' => Db::now()]);
    $scope = BookMailer::scope();
    $ok('Book enviado deixa confidenciais de fora', !isset($scope[$conf]) && isset($scope[$run]));
    $pdf = KpiBook::render(KpiData::build($scope, 0, 30, '2026-11-01', '2026-11-30'), 'teste', 'teste');
    $ok('PDF do Book gerado (' . number_format(strlen($pdf) / 1024, 0) . ' KB)', str_starts_with($pdf, '%PDF'));
    Settings::set(['book_users' => '']);
    $ok('sem destinatário não envia', BookMailer::send(true)[0] === 0);
    $ok('rotina vmobook registrada', countElementsInTable('glpi_crontasks', ['itemtype' => 'GlpiPlugin\\Vmo\\Jobs', 'name' => 'vmobook']) === 1);
} finally {
    $DB->rollBack();
}
echo $fail ? "\n$fail falha(s).\n" : "\nTodos os testes do procedimento passaram.\n";
exit($fail ? 1 : 0);
