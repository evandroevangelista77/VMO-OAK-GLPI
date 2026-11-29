<?php

namespace GlpiPlugin\Vmo;

/**
 * De onde vêm as Requisições de Iniciativa.
 *
 * Em produção todos os chamados entram pelo portal da Central de Ajuda (plugin "ajuda"), então listar todo
 * chamado aberto traria o suporte inteiro. Padrão ("portal"): ideias do Portal OAK (pedidos sem chamado, que a
 * Central grava direto no VMO) + chamados das categorias ITIL escolhidas (por padrão "Requisição de inovação",
 * a categoria que a Central usa). "all" mantém o comportamento antigo: todo chamado aberto sem iniciativa.
 */
class RequestSource
{
    public const MODES = [
        'portal' => 'Ideias do Portal OAK + chamados das categorias escolhidas',
        'all'    => 'Todos os chamados abertos sem iniciativa',
    ];
    /** Categoria ITIL que a Central de Ajuda usa para requisição de inovação. */
    public const DEFAULT_CATEGORY = 'Requisição de inovação';

    public static function mode(): string
    {
        $m = Settings::get('req_source', 'portal');
        return isset(self::MODES[$m]) ? $m : 'portal';
    }

    /** Categorias escolhidas (ids). Vazio na configuração = a categoria padrão da Central, se existir. */
    public static function categories(): array
    {
        $raw = Settings::get('req_itilcats', '');
        if ($raw === '') {
            $id = self::defaultCategory();
            return $id ? [$id] : [];
        }
        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    public static function defaultCategory(): int
    {
        global $DB;
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_itilcategories', 'WHERE' => ['name' => self::DEFAULT_CATEGORY], 'ORDER' => ['id ASC'], 'LIMIT' => 1]) as $r) {
            return (int) $r['id'];
        }
        return 0;
    }

    /** Categorias escolhidas com as subcategorias. */
    public static function categoryTree(): array
    {
        $ids = [];
        foreach (self::categories() as $c) {
            foreach (getSonsOf('glpi_itilcategories', $c) as $s) {
                $ids[(int) $s] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Condição extra para glpi_tickets (acrescentar com $where[] = ...). Null = sem restrição (modo "all").
     */
    public static function ticketCondition(): ?array
    {
        if (self::mode() === 'all') {
            return null;
        }
        $ids = self::categoryTree();
        return $ids ? ['itilcategories_id' => $ids] : ['id' => 0];
    }

    /** Aplica a condição a um WHERE de glpi_tickets. */
    public static function apply(array $where): array
    {
        $c = self::ticketCondition();
        if ($c !== null) {
            $where[] = $c;
        }
        return $where;
    }

    /** Frase curta para subtítulos: de onde vêm os pedidos. */
    public static function describe(): string
    {
        if (self::mode() === 'all') {
            return 'Os pedidos chegam pelas ideias do Portal OAK e por qualquer chamado aberto ainda sem iniciativa.';
        }
        $names = array_map(fn ($id) => \Dropdown::getDropdownName('glpi_itilcategories', $id), self::categories());
        return $names
            ? 'Os pedidos chegam pelas ideias do Portal OAK e pelos chamados da categoria ' . implode(', ', $names) . '.'
            : 'Os pedidos chegam pelas ideias do Portal OAK (nenhuma categoria de chamado escolhida em Configuração).';
    }

    /** Lista de categorias ITIL ativas (id => nome completo), para a Configuração. */
    public static function options(): array
    {
        global $DB;
        $o = [];
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_itilcategories', 'ORDER' => ['completename ASC'], 'LIMIT' => 1000]) as $r) {
            $o[(int) $r['id']] = (string) $r['completename'];
        }
        return $o;
    }

    public static function save(string $mode, array $cats): void
    {
        if (!Access::canConfigure()) {
            throw RuleException::denied();
        }
        $cats = array_values(array_unique(array_filter(array_map('intval', $cats))));
        Settings::set(['req_source' => isset(self::MODES[$mode]) ? $mode : 'portal', 'req_itilcats' => implode(',', $cats)]);
        Audit::log('Settings', 0, 'request_source', ['modo' => $mode, 'categorias' => $cats]);
    }
}
