<?php

namespace GlpiPlugin\Vmo;

/**
 * Mapa estratégico da OAK (Portfólio Estratégico OAK): as 4 perspectivas e os 20 objetivos estratégicos.
 *
 * É o único conteúdo que o VMO traz pronto: na instalação, se o catálogo ainda não tem perspectivas nem
 * objetivos, eles são cadastrados na entidade raiz (recursivos). Nada mais é semeado (sem iniciativas,
 * tarefas, donos executivos ou exemplos). Depois disso o administrador mantém o mapa em Configuração.
 */
class StrategicMap
{
    public const PERSPECTIVES = [
        'EF'  => 'Econômico-Financeira',
        'MC'  => 'Mercado e Cliente',
        'PIT' => 'Processos e Tecnologia',
        'PH'  => 'Patrimônio Humano',
    ];

    public const OBJECTIVES = [
        'EF1'  => 'Atingir meta de faturamento',
        'EF2'  => 'Garantir rentabilidade e fluxo de caixa',
        'EF3'  => 'Controlar custos e despesas',
        'MC1'  => 'Crescer no mercado Enterprise',
        'MC2'  => 'Fortalecer o relacionamento com o cliente',
        'MC3'  => 'Aumentar vendas em Cyber',
        'MC4'  => 'Ampliar o cross sell',
        'MC5'  => 'Fortalecer o posicionamento do NEX',
        'MC6'  => 'Ter um Marketing Estratégico',
        'PIT1' => 'Criar oferta de body cam com maior valor agregado',
        'PIT2' => 'Ter gestão de portfólio',
        'PIT3' => 'Ampliar valor agregado ao mercado (identidade OAK)',
        'PIT4' => 'Desenvolver parcerias que gerem novos negócios',
        'PIT5' => 'Desenvolver solução de câmera para o mercado privado',
        'PIT6' => 'Implantar rituais de gestão em todos os níveis',
        'PIT7' => 'Ter capacidade de investimento',
        'PIT8' => 'Desenvolver processos alinhados aos objetivos estratégicos',
        'PH1'  => 'Ter equipe de vendas de alto desempenho',
        'PH2'  => 'Ter equipe de sustentação ao negócio de alto desempenho',
        'PH3'  => 'Disseminar a estratégia para todos os níveis',
    ];

    /**
     * Cadastra o mapa só quando o catálogo está vazio (instalação nova). Devolve quantos itens criou.
     * Não altera nada que o administrador já tenha cadastrado.
     */
    public static function seedIfEmpty(): int
    {
        global $DB;
        $t = Db::t('catalogs');
        if (!$DB->tableExists($t) || countElementsInTable($t, ['kind' => ['perspective', 'objective']]) > 0) {
            return 0;
        }
        $now = Db::now();
        $n = 0;
        foreach (['perspective' => self::PERSPECTIVES, 'objective' => self::OBJECTIVES] as $kind => $items) {
            foreach ($items as $code => $name) {
                $DB->insert($t, ['entities_id' => 0, 'is_recursive' => 1, 'kind' => $kind, 'code' => $code, 'name' => $name, 'is_active' => 1, 'date_creation' => $now, 'date_mod' => $now]);
                $n++;
            }
        }
        return $n;
    }
}
