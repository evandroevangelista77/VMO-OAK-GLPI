<?php

namespace GlpiPlugin\Vmo;

use Session;

/**
 * Governança do Comitê Estratégico: checkpoints quinzenais, ata de decisões, farol calculado e
 * limite de iniciativas em execução por gestor da iniciativa (regras da planilha do Portfólio Estratégico).
 */
class Committee
{
    public const FAROL = ['green' => ['Saudável', '#22c55e'], 'yellow' => ['Atenção', '#f59e0b'], 'red' => ['Crítico', '#ef4444'], 'done' => ['Concluída', '#64748b']];
    public const DECISIONS = ['enter' => 'Aprovar entrada', 'follow' => 'Seguir', 'adjust' => 'Ajustar', 'reinforce' => 'Reforçar', 'reprioritize' => 'Repriorizar', 'close' => 'Encerrar', 'refuse' => 'Recusar'];
    public const SIGNALS = ['green' => 'Saudável', 'yellow' => 'Atenção', 'red' => 'Crítico'];

    /** Dono executivo de uma iniciativa: o cadastrado no catálogo "Donos executivos" ou, na falta, o patrocinador (usuário). @return array{0:string,1:string,2:int} [chave, nome, id do usuário ou 0] */
    public static function owner(array $r): array
    {
        if ((int) ($r['catalogs_id_owner'] ?? 0) > 0) {
            $c = Db::row('catalogs', (int) $r['catalogs_id_owner']);
            if ($c) {
                return ['c' . (int) $c['id'], (string) $c['name'], 0];
            }
        }
        if ((int) ($r['users_id_sponsor'] ?? 0) > 0) {
            return ['u' . (int) $r['users_id_sponsor'], Db::userName((int) $r['users_id_sponsor']), (int) $r['users_id_sponsor']];
        }
        return ['0', 'Sem dono executivo', 0];
    }

    /** Gestor da iniciativa: base da capacidade (limite de iniciativas em execução, procedimento 2.059, 6.8). @return array{0:string,1:string,2:int} */
    public static function manager(array $r): array
    {
        $u = (int) ($r['users_id_manager'] ?? 0);
        return $u > 0 ? ['u' . $u, Db::userName($u), $u] : ['0', 'Sem gestor definido', 0];
    }

    public static function wipLimit(): int
    {
        return max(1, (int) Settings::get('wip_limit', '3'));
    }

    // ---------- checkpoints ----------

    public static function checkpoints(int $initiativeId): array
    {
        return Db::rows('checkpoints', ['initiatives_id' => $initiativeId], ['checkpoint_date DESC', 'id DESC']);
    }

    public static function addCheckpoint(int $initiativeId, array $in): int
    {
        global $DB;
        $init = Initiative::load($initiativeId);
        if (!Access::canUpdate() || !Access::canSeeInitiative($init)) {
            throw RuleException::denied();
        }
        $date = Db::date($in['checkpoint_date'] ?? '') ?: Db::today();
        $pct = Calc::parseNumber((string) ($in['progress'] ?? ''));
        if ($pct !== null && ($pct < 0 || $pct > 100)) {
            throw new RuleException('O % de avanço deve estar entre 0 e 100.');
        }
        $block = Db::text($in['blocker'] ?? '', 4000);
        // próximos passos: ação + responsável (até 5 linhas)
        $steps = [];
        foreach ((array) ($in['ns_action'] ?? []) as $k => $a) {
            $a = Db::text((string) $a, 500);
            if ($a !== '') {
                $steps[] = ['a' => $a, 'u' => max(0, (int) (((array) ($in['ns_user'] ?? []))[$k] ?? 0))];
            }
        }
        $steps = array_slice($steps, 0, 5);
        $forecast = Db::date($in['forecast_end'] ?? '');
        $id = Db::insert('checkpoints', [
            'initiatives_id' => $initiativeId, 'checkpoint_date' => $date, 'users_id' => (int) Session::getLoginUserID(), 'progress' => $pct,
            'farol_declared' => isset(self::SIGNALS[$in['farol_declared'] ?? '']) ? $in['farol_declared'] : null,
            'advanced' => Db::text($in['advanced'] ?? '', 4000) ?: null, 'blocker' => $block ?: null, 'has_block' => empty($in['has_block']) ? 0 : 1,
            'action_needed' => Db::text($in['action_needed'] ?? '', 4000) ?: null, 'needs_committee' => empty($in['needs_committee']) ? 0 : 1,
            'forecast_end' => $forecast ?: null, 'deadline_risk' => Db::text($in['deadline_risk'] ?? '', 4000) ?: null, 'risks' => Db::text($in['risks'] ?? '', 4000) ?: null,
            'next_steps' => $steps ? json_encode($steps, JSON_UNESCAPED_UNICODE) : null, 'date_creation' => Db::now(),
        ]);
        // a previsão informada no checkpoint passa a ser a previsão de término da iniciativa (a baseline não muda)
        $DB->update(Initiative::getTable(), ['last_update_at' => Db::now()] + ($forecast ? ['forecast_end' => $forecast] : []), ['id' => $initiativeId]);
        Audit::log('Checkpoint', $id, 'create', ['data' => $date, 'farol' => $in['farol_declared'] ?? null], 0, (int) $init['entities_id']);
        if (!empty($in['notify_requester'])) {
            self::notifyRequester($init, Db::row('checkpoints', $id) ?? []);
        }
        return $id;
    }

    /** Passos do checkpoint: [['a' => ação, 'u' => users_id], ...]. */
    public static function steps(array $cp): array
    {
        $s = json_decode((string) ($cp['next_steps'] ?? ''), true);
        return is_array($s) ? $s : [];
    }

    /** Texto do checkpoint para o solicitante (acompanhamento do chamado e aviso no Meu Painel). */
    public static function summary(array $init, array $cp): string
    {
        $l = [];
        $l[] = 'Checkpoint quinzenal de ' . Menu::date($cp['checkpoint_date'] ?? null) . ' · ' . $init['code'] . ' · ' . $init['name'];
        $l[] = 'Status: ' . ($cp['progress'] === null ? 'avanço não informado' : number_format((float) $cp['progress'], 0) . '% de avanço')
            . (!empty($cp['farol_declared']) ? ' · saúde ' . (self::SIGNALS[$cp['farol_declared']] ?? '') : '');
        foreach (['advanced' => 'Entregas', 'deadline_risk' => 'Marcos em risco', 'risks' => 'Riscos e ação prevista', 'blocker' => 'Impedimentos'] as $f => $t) {
            if (!empty($cp[$f])) {
                $l[] = "$t: " . $cp[$f];
            }
        }
        if (!empty($cp['forecast_end'])) {
            $l[] = 'Previsão de término: ' . Menu::date($cp['forecast_end']);
        }
        $steps = self::steps($cp);
        if ($steps) {
            $l[] = 'Próximos passos:';
            foreach ($steps as $s) {
                $l[] = '- ' . $s['a'] . ($s['u'] ? ' (' . Db::userName((int) $s['u']) . ')' : '');
            }
        } elseif (!empty($cp['action_needed'])) {
            $l[] = 'Próximos passos: ' . $cp['action_needed'];
        }
        if (!empty($cp['needs_committee'])) {
            $l[] = 'A iniciativa foi levada ao Comitê para decisão.';
        }
        return implode("\n", $l);
    }

    /**
     * Informa o solicitante (procedimento 2.059, 5 e 6.4): acompanhamento público nos chamados de origem ainda abertos
     * (o GLPI notifica o requerente por e-mail) e aviso no Meu Painel do requisitante do TAP. Nunca interrompe o registro.
     * @return int quantos destinos foram avisados
     */
    public static function notifyRequester(array $init, array $cp): int
    {
        return $cp ? self::notifyRequesterText($init, self::summary($init, $cp), 'cp:' . (int) $cp['id'], $init['code'] . ': checkpoint quinzenal registrado') : 0;
    }

    /** Acompanhamento público nos chamados de origem abertos + aviso no Meu Painel do requisitante do TAP. */
    public static function notifyRequesterText(array $init, string $text, string $dedup, string $title): int
    {
        global $DB;
        $n = 0;
        try {
            foreach ($DB->request(['FROM' => Db::t('item_links'), 'WHERE' => ['initiatives_id' => (int) $init['id'], 'itemtype' => 'Ticket']]) as $l) {
                $t = new \Ticket();
                if (!$t->getFromDB((int) $l['items_id']) || !empty($t->fields['is_deleted']) || in_array((int) $t->fields['status'], [\CommonITILObject::SOLVED, \CommonITILObject::CLOSED], true)) {
                    continue;
                }
                $f = new \ITILFollowup();
                if ($f->add(['itemtype' => 'Ticket', 'items_id' => (int) $l['items_id'], 'content' => nl2br(htmlspecialchars($text, ENT_QUOTES)), 'is_private' => 0, 'users_id' => (int) Session::getLoginUserID()])) {
                    $n++;
                }
            }
        } catch (\Throwable $e) {
            trigger_error('VMO: acompanhamento do checkpoint não gravado: ' . $e->getMessage(), E_USER_WARNING);
        }
        $c = Charter::forInitiative((int) $init['id']);
        $req = (int) ($c['requester_users_id'] ?? 0);
        if ($req > 0 && $req !== (int) Session::getLoginUserID()
            && Outbox::push($req, 'requester', $title, $dedup, 'Initiative', (int) $init['id'], mb_substr($text, 0, 480), (int) $init['entities_id'])) {
            $n++;
        }
        return $n;
    }

    // ---------- farol calculado (não negociado) ----------

    /**
     * Crítico: sem atualização há mais de 30 dias ou marco atrasado há mais de 15; atenção: mais de 15 dias sem atualização,
     * marco atrasado ou bloqueio aberto; saudável caso contrário. Iniciativa concluída/encerrada aparece como "Concluída".
     *
     * @return array{key:?string,label:string,color:string,days:?int,delay:int,block:bool}
     */
    public static function farol(array $init, ?array $lastCheckpoint = null): array
    {
        $none = ['key' => null, 'label' => '—', 'color' => '#94a3b8', 'days' => null, 'delay' => 0, 'block' => false];
        if (in_array($init['status'], ['delivered', 'measuring', 'closed'], true)) {
            return ['key' => 'done', 'label' => 'Concluída', 'color' => self::FAROL['done'][1]] + $none;
        }
        if (!in_array($init['status'], ['approved', 'running', 'suspended'], true)) {
            return $none;
        }
        $lastCheckpoint ??= (self::checkpoints((int) $init['id'])[0] ?? null);
        $ref = $lastCheckpoint['checkpoint_date'] ?? substr((string) ($init['last_update_at'] ?: $init['date_creation']), 0, 10);
        $days = $ref ? max(0, (int) floor((strtotime(Db::today()) - strtotime($ref)) / 86400)) : null;
        $ms = Db::rows('tasks', ['initiatives_id' => (int) $init['id'], 'is_deleted' => 0, 'is_milestone' => 1, 'status' => ['todo', 'doing']], ['planned_end ASC'], 1)[0] ?? null;
        $delay = $ms && $ms['planned_end'] ? max(0, (int) floor((strtotime(Db::today()) - strtotime($ms['planned_end'])) / 86400)) : 0;
        $block = !empty($lastCheckpoint['has_block']);
        $key = ($days ?? 0) > 30 || $delay > 15 ? 'red' : (($days ?? 0) > 15 || $delay > 0 || $block ? 'yellow' : 'green');
        return ['key' => $key, 'label' => self::FAROL[$key][0], 'color' => self::FAROL[$key][1], 'days' => $days, 'delay' => $delay, 'block' => $block];
    }

    // ---------- ata de decisões ----------

    public static function addDecision(array $in): int
    {
        if (!Access::canUpdate()) {
            throw RuleException::denied();
        }
        $iid = max(0, (int) ($in['initiatives_id'] ?? 0));
        $entity = 0;
        if ($iid > 0) {
            $init = Initiative::load($iid);
            if (!Access::canSeeInitiative($init)) {
                throw RuleException::denied();
            }
            $entity = (int) $init['entities_id'];
        }
        $title = Db::text($in['title'] ?? '', 255);
        if ($title === '') {
            throw new RuleException('Informe a decisão ou o tema.');
        }
        $kind = isset(self::DECISIONS[$in['decision_kind'] ?? '']) ? $in['decision_kind'] : null;
        $id = Db::insert('decisions', ['initiatives_id' => $iid, 'title' => $title, 'decision_text' => Db::text($in['decision_text'] ?? '', 8000) ?: null,
            'decision_kind' => $kind, 'committee_date' => Db::date($in['committee_date'] ?? '') ?: Db::today(), 'users_id_owner' => max(0, (int) ($in['users_id_owner'] ?? 0)),
            'due_date' => Db::date($in['due_date'] ?? ''), 'users_id' => (int) Session::getLoginUserID(), 'decided_at' => Db::now()]);
        Audit::log('Decision', $id, 'create', ['titulo' => $title, 'tipo' => $kind], 0, $entity);
        // ajuste ou reforço volta ao plano da iniciativa como tarefa (procedimento 2.059, 6.5)
        if ($iid > 0 && in_array($kind, ['adjust', 'reinforce'], true)) {
            $taskId = self::decisionToPlan($id);
            $_SESSION['vmo_notices'][] = $taskId
                ? 'A decisão voltou ao plano: tarefa criada na aba Tarefas da iniciativa.'
                : 'Decisão registrada. A tarefa no plano não foi criada (iniciativa encerrada, cancelada ou sem permissão de edição); inclua o ajuste manualmente.';
        }
        return $id;
    }

    /** Cria no plano da iniciativa a tarefa da decisão de ajuste/reforço (responsável e prazo da decisão). Devolve o id ou 0. */
    public static function decisionToPlan(int $decisionId): int
    {
        global $DB;
        $d = Db::row('decisions', $decisionId);
        if (!$d || !(int) $d['initiatives_id'] || (int) ($d['tasks_id'] ?? 0) > 0) {
            return (int) ($d['tasks_id'] ?? 0);
        }
        try {
            $due = $d['due_date'] ?: null;
            $start = Db::today();
            $taskId = Task::save((int) $d['initiatives_id'], 0, [
                'name' => 'Decisão do Comitê (' . mb_strtolower(self::DECISIONS[$d['decision_kind']] ?? 'ajuste') . '): ' . mb_substr($d['title'], 0, 200),
                'description' => trim(($d['decision_text'] ?? '') . "\n\nOrigem: decisão do Comitê de " . Menu::date($d['committee_date'])),
                'users_id_responsible' => (int) $d['users_id_owner'], 'planned_start' => $due && $due < $start ? $due : $start, 'planned_end' => $due, 'priority' => 4,
            ]);
            $DB->update(Db::t('decisions'), ['tasks_id' => $taskId], ['id' => $decisionId]);
            return $taskId;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function toggleDecision(int $id): void
    {
        global $DB;
        $d = Db::row('decisions', $id) ?? throw new RuleException('Decisão não encontrada.', 404);
        if (!Access::canUpdate()) {
            throw RuleException::denied();
        }
        if ((int) $d['initiatives_id'] > 0 && !Access::canSeeInitiative(Initiative::load((int) $d['initiatives_id']))) {
            throw RuleException::denied();
        }
        $DB->update(Db::t('decisions'), ['is_done' => $d['is_done'] ? 0 : 1], ['id' => $id]);
        Audit::log('Decision', $id, $d['is_done'] ? 'reopen' : 'done', [], 0, 0);
    }

    /** Decisões da ata visíveis ao usuário (as gerais e as de iniciativas que ele vê). */
    public static function decisions(array $visibleIds, bool $onlyOpen = false): array
    {
        $where = ['OR' => [['initiatives_id' => 0], ['initiatives_id' => $visibleIds ?: [-1]]]];
        if ($onlyOpen) {
            $where = ['AND' => [$where, ['is_done' => 0]]];
        }
        return Db::rows('decisions', $where, ['committee_date DESC', 'id DESC'], 200);
    }

    // ---------- atas em anexo ----------

    public const MINUTES_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'txt', 'png', 'jpg', 'jpeg'];
    public const MINUTES_MAX = 20 * 1024 * 1024;

    private static function minutesDir(): string
    {
        $dir = rtrim(GLPI_VAR_DIR, '/') . '/_plugins/vmo/atas';
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuleException('Não foi possível criar a pasta das atas no servidor.');
        }
        return $dir;
    }

    /** Atas do comitê (as do brainstorm e a documentação ficam na iniciativa). */
    public static function minutes(): array
    {
        return Db::rows('minutes', ['kind' => 'committee'] + Access::entityCriteria(Db::t('minutes')), ['meeting_date DESC', 'id DESC'], 100);
    }

    /** Atas do brainstorm anexadas a uma iniciativa. */
    public static function brainstormMinutes(int $initiativeId): array
    {
        return Db::rows('minutes', ['kind' => 'brainstorm', 'initiatives_id' => $initiativeId], ['meeting_date DESC', 'id DESC']);
    }

    /** Documentação anexada a uma iniciativa (especificação, manual, apresentação...), em qualquer situação. */
    public static function docs(int $initiativeId): array
    {
        return Db::rows('minutes', ['kind' => 'doc', 'initiatives_id' => $initiativeId], ['meeting_date DESC', 'id DESC']);
    }

    public static function addMinutes(array $in, array $file): int
    {
        $kind = in_array($in['kind'] ?? '', ['brainstorm', 'doc'], true) ? $in['kind'] : 'committee';
        $iid = $kind !== 'committee' ? max(0, (int) ($in['initiatives_id'] ?? 0)) : 0;
        $init = null;
        if ($kind !== 'committee') {
            // a ata do brainstorm acompanha a iniciativa: quem pode criar ou editar a iniciativa pode anexá-la
            $init = Initiative::load($iid);
            if ((!Access::canUpdate() && !Access::canCreate()) || !Access::canSeeInitiative($init)) {
                throw RuleException::denied();
            }
        } elseif (!Access::canUpdate()) {
            throw RuleException::denied();
        }
        if (empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new RuleException('Escolha o arquivo da ata (falha no envio ou arquivo grande demais).');
        }
        $orig = Db::text(basename((string) $file['name']), 255);
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, self::MINUTES_EXT, true)) {
            throw new RuleException('Tipo de arquivo não permitido. Use: ' . implode(', ', self::MINUTES_EXT) . '.');
        }
        if ((int) $file['size'] > self::MINUTES_MAX) {
            throw new RuleException('O arquivo passa de 20 MB.');
        }
        $stored = bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], self::minutesDir() . '/' . $stored)) {
            throw new RuleException('Não foi possível gravar o arquivo da ata.');
        }
        $date = Db::date($in['meeting_date'] ?? '') ?: Db::today();
        $title = Db::text($in['title'] ?? '', 255) ?: ($kind === 'doc' ? pathinfo($orig, PATHINFO_FILENAME) : ($kind === 'brainstorm' ? 'Ata do brainstorm de ' : 'Ata do comitê de ') . date('d/m/Y', strtotime($date)));
        $entity = $init ? (int) $init['entities_id'] : (int) ($_SESSION['glpiactive_entity'] ?? 0);
        $id = Db::insert('minutes', ['entities_id' => $entity, 'kind' => $kind, 'initiatives_id' => $iid, 'meeting_date' => $date, 'title' => $title, 'notes' => Db::text($in['notes'] ?? '', 4000) ?: null, 'section' => $kind === 'doc' && isset(Phase::SECTIONS[$in['section'] ?? '']) ? $in['section'] : null, 'original_name' => $orig,
            'stored_name' => $stored, 'mime' => Db::text((string) ($file['type'] ?? ''), 120) ?: null, 'size' => (int) $file['size'], 'users_id' => (int) Session::getLoginUserID(), 'date_creation' => Db::now()]);
        Audit::log('Minutes', $id, 'create', ['titulo' => $title, 'arquivo' => $orig], 0, $entity);
        return $id;
    }

    /**
     * Guarda um arquivo gerado pelo plugin (PDF do TAP, do status report) na Documentação da iniciativa. Se $existing apontar para um
     * documento já gerado, troca o conteúdo dele (mesmo registro). Quem chama já conferiu o direito de editar a iniciativa.
     */
    public static function storeGenerated(array $init, string $section, string $title, string $fileName, string $bytes, int $existing = 0): int
    {
        global $DB;
        $dir = self::minutesDir();
        $cur = $existing ? Db::row('minutes', $existing) : null;
        if ($cur && ((int) $cur['initiatives_id'] !== (int) $init['id'] || $cur['kind'] !== 'doc')) {
            $cur = null;
        }
        $stored = bin2hex(random_bytes(16)) . '.pdf';
        if (file_put_contents($dir . '/' . $stored, $bytes) === false) {
            throw new RuleException('Não foi possível gravar o PDF na documentação.');
        }
        $row = ['title' => Db::text($title, 255), 'original_name' => Db::text($fileName, 255), 'stored_name' => $stored, 'mime' => 'application/pdf', 'size' => strlen($bytes), 'meeting_date' => Db::today()];
        if ($cur) {
            @unlink($dir . '/' . basename($cur['stored_name']));
            $DB->update(Db::t('minutes'), $row, ['id' => (int) $cur['id']]);
            return (int) $cur['id'];
        }
        return Db::insert('minutes', $row + ['entities_id' => (int) $init['entities_id'], 'kind' => 'doc', 'initiatives_id' => (int) $init['id'], 'section' => $section, 'users_id' => (int) Session::getLoginUserID(), 'date_creation' => Db::now()]);
    }

    /** Linha da ata + caminho do arquivo, após conferir o acesso à entidade. */
    public static function minutesFile(int $id): array
    {
        $m = Db::row('minutes', $id) ?? throw new RuleException('Ata não encontrada.', 404);
        if (!Session::haveAccessToEntity((int) $m['entities_id'])) {
            throw new RuleException('Ata não encontrada.', 404);
        }
        if (in_array($m['kind'] ?? '', ['brainstorm', 'doc'], true) && (int) $m['initiatives_id'] > 0) {
            try {
                $init = Initiative::load((int) $m['initiatives_id']);
            } catch (\Throwable) {
                throw new RuleException('Ata não encontrada.', 404);
            }
            if (!Access::canSeeInitiative($init)) {
                throw new RuleException('Ata não encontrada.', 404);
            }
        }
        $path = self::minutesDir() . '/' . basename($m['stored_name']);
        if (!is_file($path)) {
            throw new RuleException('O arquivo desta ata não está mais no servidor.', 404);
        }
        return [$m, $path];
    }

    public static function deleteMinutes(int $id): void
    {
        global $DB;
        $m = Db::row('minutes', $id) ?? throw new RuleException('Ata não encontrada.', 404);
        if (!Session::haveAccessToEntity((int) $m['entities_id']) || (!Access::canConfigure() && (int) $m['users_id'] !== (int) Session::getLoginUserID())) {
            throw RuleException::denied();
        }
        @unlink(self::minutesDir() . '/' . basename($m['stored_name']));
        $DB->delete(Db::t('minutes'), ['id' => $id]);
        Audit::log('Minutes', $id, 'delete', ['titulo' => $m['title']], 0, (int) $m['entities_id']);
    }
}
