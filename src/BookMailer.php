<?php

namespace GlpiPlugin\Vmo;

/**
 * Book VMO mensal à diretoria (procedimento 2.059, 6.7): no início de cada mês gera o Book do mês anterior e envia
 * por e-mail (PDF anexo, pelo e-mail configurado no GLPI) aos destinatários escolhidos em Configuração, com aviso no
 * Meu Painel de cada um. Iniciativas confidenciais ficam fora do anexo (quem tem acesso gera o Book completo na tela).
 */
class BookMailer
{
    /** Destinatários configurados (ids de usuário). */
    public static function recipients(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) Settings::get('book_users', '')))));
    }

    public static function save(array $users): void
    {
        if (!Access::canConfigure()) {
            throw RuleException::denied();
        }
        $users = array_values(array_unique(array_filter(array_map('intval', $users))));
        Settings::set(['book_users' => implode(',', $users)]);
        Audit::log('Settings', 0, 'book_recipients', ['destinatarios' => $users]);
    }

    /** Mês anterior a $today: [primeiro dia, último dia, 'AAAA-MM']. */
    public static function previousMonth(?string $today = null): array
    {
        $first = new \DateTimeImmutable(($today ?: Db::today()) . ' 00:00:00');
        $first = $first->modify('first day of previous month');
        return [$first->format('Y-m-d'), $first->modify('last day of this month')->format('Y-m-d'), $first->format('Y-m')];
    }

    /** Iniciativas que entram no Book enviado por e-mail: todas as ativas que não são confidenciais. */
    public static function scope(): array
    {
        global $DB;
        $rows = [];
        foreach ($DB->request(['FROM' => Initiative::getTable(), 'WHERE' => ['is_deleted' => 0, 'confidentiality' => 0], 'ORDER' => ['code ASC']]) as $r) {
            $rows[(int) $r['id']] = $r;
        }
        return $rows;
    }

    /**
     * Envia o Book do mês anterior. Sem $force, envia uma vez por mês (a rotina diária chama todo dia).
     * @return array{0:int,1:string} [quantos e-mails saíram, resumo]
     */
    public static function send(bool $force = false): array
    {
        global $CFG_GLPI;
        $users = self::recipients();
        if (!$users) {
            return [0, 'Nenhum destinatário do Book configurado.'];
        }
        [$from, $to, $month] = self::previousMonth();
        if (!$force && Settings::get('book_last', '') === $month) {
            return [0, "Book de $month já enviado."];
        }
        $d = KpiData::build(self::scope(), 0, 30, $from, $to);
        $title = KpiBook::title($d);
        $pdf = KpiBook::render($d, 'Portfólio (iniciativas não confidenciais)', 'VMO · envio automático');
        $link = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/vmo/front/indicators.php';
        $sent = 0;
        $fail = [];
        foreach ($users as $u) {
            $email = (string) \UserEmail::getDefaultForUser($u);
            $ok = false;
            if ($email !== '' && \GLPIMailer::validateAddress($email)) {
                try {
                    $mm = new \GLPIMailer();
                    $m = $mm->getEmail();
                    $m->from(new \Symfony\Component\Mime\Address((string) $CFG_GLPI['admin_email'], (string) ($CFG_GLPI['admin_email_name'] ?? 'GLPI')));
                    $m->to($email);
                    $m->subject($title);
                    $m->html('<p>Olá, ' . htmlspecialchars(Db::userName($u), ENT_QUOTES) . '.</p><p>Segue em anexo o <b>' . htmlspecialchars($title, ENT_QUOTES)
                        . '</b>, com o desempenho do portfólio estratégico em ' . Menu::date($from) . ' a ' . Menu::date($to) . ' (procedimento 2.059).</p>'
                        . '<p>Iniciativas confidenciais não entram no anexo; quem tem acesso gera o Book completo em <a href="' . htmlspecialchars($link, ENT_QUOTES) . '">VMO → KPIs</a>.</p>');
                    $m->attach($pdf, $title . '.pdf', 'application/pdf');
                    $ok = (bool) $mm->send();
                } catch (\Throwable $e) {
                    trigger_error('VMO: envio do Book falhou para ' . $u . ': ' . $e->getMessage(), E_USER_WARNING);
                }
            }
            $ok ? $sent++ : $fail[] = Db::userName($u);
            Outbox::push($u, 'book', $title . ($ok ? ' enviado por e-mail' : ' disponível'), 'book:' . $month . ($force ? ':' . time() : ''), '', 0,
                $ok ? 'O PDF foi enviado para o seu e-mail.' : 'Gere o Book em VMO → KPIs (o e-mail não pôde ser enviado).');
        }
        Settings::set(['book_last' => $month]);
        Audit::log('Kpi', 0, 'book_sent', ['mes' => $month, 'enviados' => $sent, 'falhas' => $fail]);
        return [$sent, "Book de $month: $sent e-mail(s) enviado(s)" . ($fail ? '; sem envio para ' . implode(', ', $fail) . ' (e-mail do usuário ou do GLPI não configurado)' : '') . '.'];
    }
}
