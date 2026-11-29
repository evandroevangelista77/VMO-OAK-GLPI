<?php

namespace GlpiPlugin\Vmo;

/**
 * Pedidos de iniciativa vindos de fora do VMO (hoje: "Tem uma ideia de melhoria?" do Portal OAK / Central de Ajuda),
 * sem passar pelos chamados do GLPI. Entram em "Requisições de Iniciativa", no grupo "Ideias do Portal": o time de VMO
 * registra a iniciativa (nasce na Captura, ligada ao pedido) ou encerra com um motivo. Quem enviou acompanha a situação
 * pela origem (a Central lê com mine()).
 *
 * Entrada pública para outros plugins (não exige direito no VMO, só usuário logado):
 *   if (class_exists(\GlpiPlugin\Vmo\Intake::class) && \GlpiPlugin\Vmo\Intake::available()) {
 *       $id = \GlpiPlugin\Vmo\Intake::submit(['title' => ..., 'problem' => ..., 'proposal' => ..., 'gains' => [...], 'benefit' => ..., 'area' => ...,
 *           'horizon' => ..., 'transcript' => ..., 'source' => 'ajuda', 'source_ref' => 12, 'entities_id' => N]);
 *   }
 */
class Intake
{
    public const STATUS = [
        'new'        => ['Recebida', '#3b82f6'],
        'registered' => ['Virou iniciativa', '#22c55e'],
        'declined'   => ['Não seguirá', '#94a3b8'],
    ];

    public static function available(): bool
    {
        global $DB;
        return \Plugin::isPluginActive('vmo') && $DB->tableExists(Db::t('intakes'));
    }

    /** Recebe um pedido. Devolve o id. */
    public static function submit(array $in): int
    {
        $uid = (int) \Session::getLoginUserID();
        if ($uid <= 0) {
            throw new RuleException('Entre no GLPI para enviar a ideia.');
        }
        $title = Db::text($in['title'] ?? '', 255);
        $problem = Db::text($in['problem'] ?? '', 8000);
        $proposal = Db::text($in['proposal'] ?? '', 8000);
        if (mb_strlen($title) < 5) {
            throw new RuleException('Dê um nome curto para a ideia (pelo menos 5 caracteres).');
        }
        if (mb_strlen($problem) < 15) {
            throw new RuleException('Conte qual problema ou oportunidade a ideia resolve (pelo menos 15 caracteres).');
        }
        if (mb_strlen($proposal) < 15) {
            throw new RuleException('Descreva o que você propõe (pelo menos 15 caracteres).');
        }
        $entity = (int) ($in['entities_id'] ?? $_SESSION['glpiactive_entity'] ?? 0);
        $active = array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [$entity]));
        if (!in_array($entity, $active, true)) {
            $entity = (int) ($_SESSION['glpiactive_entity'] ?? 0);
        }
        $gains = array_values(array_filter(array_map(fn ($g) => Db::text($g, 60), (array) ($in['gains'] ?? []))));
        $id = Db::insert('intakes', [
            'entities_id' => $entity, 'users_id' => $uid, 'title' => $title, 'problem' => $problem, 'proposal' => $proposal,
            'gains' => implode(', ', $gains), 'benefit' => Db::text($in['benefit'] ?? '', 4000), 'area' => Db::text($in['area'] ?? '', 200),
            'horizon' => Db::text($in['horizon'] ?? '', 60), 'transcript' => Db::text($in['transcript'] ?? '', 20000) ?: null,
            'source' => Db::text($in['source'] ?? 'portal', 20), 'source_ref' => (int) ($in['source_ref'] ?? 0),
            'status' => 'new', 'date_creation' => Db::now(), 'date_mod' => Db::now(),
        ]);
        // avisa o time de VMO (quem pode registrar iniciativas): em "Meu Painel" e em pop-up do Escalations
        try {
            $team = self::team($entity);
            foreach ($team as $u) {
                Outbox::push($u, 'intake', 'Nova ideia para avaliar: ' . mb_substr($title, 0, 180), 'intake:' . $id . ':' . $u, 'Intake', $id, mb_substr($problem, 0, 480), $entity);
            }
            self::popup('ideia_nova', 'intake:' . $id, $team, 'Nova ideia para avaliar: ' . $title, 'Enviada por ' . Db::userName($uid) . '. ' . mb_substr($problem, 0, 300),
                '/plugins/vmo/front/request.php?intake=' . $id, 'info', 'VMO · Ideia do Portal');
        } catch (\Throwable $e) {
            // o aviso não pode impedir o pedido
        }
        Audit::log('Intake', $id, 'create', ['title' => $title], 0, $entity);
        return $id;
    }

    /** Pop-up pelo Escalations (Api::notify), se ele estiver ativo. Nunca atrapalha o VMO. */
    private static function popup(string $type, string $key, array $users, string $title, string $summary, string $url, string $tone, string $label): void
    {
        if (!$users || !class_exists(\GlpiPlugin\Escalations\Api::class) || !\GlpiPlugin\Escalations\Api::available() || !method_exists(\GlpiPlugin\Escalations\Api::class, 'notify')) {
            return;
        }
        \GlpiPlugin\Escalations\Api::notify(['plugin' => 'vmo', 'type' => $type, 'key' => $key, 'users' => $users, 'title' => mb_substr($title, 0, 250),
            'summary' => $summary, 'url' => $url, 'tone' => $tone, 'label' => $label]);
    }

    /** Onde quem enviou acompanha a ideia (a tela da origem). */
    private static function originUrl(array $r): string
    {
        return $r['source'] === 'ajuda' ? '/plugins/ajuda/front/inovacao.php' : '/plugins/vmo/front/request.php?intake=' . (int) $r['id'];
    }

    /** Usuários que registram iniciativas (direito de criar no VMO) com acesso à entidade do pedido. */
    public static function team(int $entity): array
    {
        global $DB;
        $profiles = [];
        foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['name' => Access::$rightname]]) as $r) {
            if (((int) $r['rights']) & CREATE) {
                $profiles[] = (int) $r['profiles_id'];
            }
        }
        if (!$profiles) {
            return [];
        }
        $ancestors = array_map('intval', array_values(getAncestorsOf('glpi_entities', $entity)));
        $users = [];
        foreach ($DB->request(['SELECT' => ['pu.users_id', 'pu.entities_id', 'pu.is_recursive'], 'FROM' => 'glpi_profiles_users AS pu',
            'INNER JOIN' => ['glpi_users AS u' => ['ON' => ['pu' => 'users_id', 'u' => 'id']]],
            'WHERE' => ['pu.profiles_id' => $profiles, 'u.is_active' => 1, 'u.is_deleted' => 0]]) as $r) {
            if ((int) $r['entities_id'] === $entity || ((int) $r['is_recursive'] && in_array((int) $r['entities_id'], $ancestors, true))) {
                $users[(int) $r['users_id']] = true;
            }
        }
        return array_keys($users);
    }

    public static function get(int $id): ?array
    {
        return Db::row('intakes', $id);
    }

    /** Pedidos do usuário (para a origem mostrar "Suas ideias enviadas"). */
    public static function mine(int $userId, int $limit = 10): array
    {
        return Db::rows('intakes', ['users_id' => $userId], ['id DESC'], $limit);
    }

    /** Pedidos aguardando triagem nas entidades do usuário. */
    public static function open(): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => Db::t('intakes'), 'WHERE' => ['status' => 'new'] + Access::entityCriteria(Db::t('intakes')), 'ORDER' => ['id DESC']]), false);
    }

    /** O time de VMO pode decidir este pedido? */
    public static function canDecide(array $row): bool
    {
        return Access::canCreate() && \Session::haveAccessToEntity((int) $row['entities_id']);
    }

    public static function orFail(int $id): array
    {
        $r = self::get($id);
        if (!$r || !self::canDecide($r)) {
            throw new RuleException('Pedido não encontrado ou sem acesso a ele.', 404);
        }
        return $r;
    }

    /** A iniciativa foi registrada a partir do pedido. */
    public static function registered(int $id, int $initiativeId): void
    {
        global $DB;
        $DB->update(Db::t('intakes'), ['status' => 'registered', 'initiatives_id' => $initiativeId, 'users_id_decision' => (int) \Session::getLoginUserID(),
            'date_decision' => Db::now(), 'date_mod' => Db::now()], ['id' => $id]);
        Audit::log('Intake', $id, 'register', ['initiatives_id' => $initiativeId]);
        try {
            $r = self::get($id);
            $code = (string) (Db::row('initiatives', $initiativeId)['code'] ?? '');
            self::popup('ideia_decidida', 'intake:' . $id . ':registered', [(int) $r['users_id']], 'Sua ideia virou iniciativa: ' . $r['title'],
                'O time do VMO registrou a iniciativa' . ($code !== '' ? ' ' . $code : '') . ' a partir da sua ideia. Ela segue para avaliação e priorização no comitê.', self::originUrl($r), 'success', 'VMO · Sua ideia');
        } catch (\Throwable $e) {
        }
    }

    /** Encerra o pedido sem iniciativa. */
    public static function decline(int $id, string $reason): void
    {
        $r = self::orFail($id);
        if ($r['status'] !== 'new') {
            throw new RuleException('Este pedido já foi decidido.', 409);
        }
        $reason = Db::text($reason, 500);
        if (mb_strlen($reason) < 5) {
            throw new RuleException('Explique em poucas palavras por que a ideia não seguirá (quem enviou vê o motivo).');
        }
        global $DB;
        $DB->update(Db::t('intakes'), ['status' => 'declined', 'reason' => $reason, 'users_id_decision' => (int) \Session::getLoginUserID(),
            'date_decision' => Db::now(), 'date_mod' => Db::now()], ['id' => $id]);
        Audit::log('Intake', $id, 'decline', ['reason' => $reason], 0, (int) $r['entities_id']);
        try {
            self::popup('ideia_decidida', 'intake:' . $id . ':declined', [(int) $r['users_id']], 'Sua ideia não seguirá: ' . $r['title'], 'Motivo informado pelo VMO: ' . $reason,
                self::originUrl($r), 'warning', 'VMO · Sua ideia');
        } catch (\Throwable $e) {
        }
    }

    /** Pedido ligado à iniciativa (origem), se houver. */
    public static function forInitiative(int $initiativeId): ?array
    {
        return Db::rows('intakes', ['initiatives_id' => $initiativeId], ['id ASC'], 1)[0] ?? null;
    }

    /** Texto corrido da ideia (vira a "oportunidade" da iniciativa). */
    public static function text(array $r): string
    {
        $parts = ['Proposta: ' . $r['proposal']];
        if ($r['gains'] !== '' && $r['gains'] !== null) {
            $parts[] = 'Ganho esperado: ' . $r['gains'];
        }
        if (trim((string) $r['benefit']) !== '') {
            $parts[] = 'Como medir: ' . $r['benefit'];
        }
        if (trim((string) $r['area']) !== '') {
            $parts[] = 'Área beneficiada: ' . $r['area'];
        }
        if (trim((string) $r['horizon']) !== '') {
            $parts[] = 'Prazo desejado: ' . $r['horizon'];
        }
        return implode("\n\n", $parts);
    }
}
