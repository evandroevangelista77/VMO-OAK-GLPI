# Changelog

## 0.5.0 — 2026-12-02

Aderência ao **procedimento 2.059 — Gestão de Valor e Portfólio Estratégico (Rev00)**.

* **Limite por gestor da iniciativa (6.4 e 6.8)**: sempre ativo (padrão 3, em Configuração → Governança). Iniciar ou retomar a execução exige gestor definido e vaga no limite dele. A capacidade do Dashboard, a carga do Comitê, o Book e o escalonamento passam a contar por gestor da iniciativa (antes era por dono executivo/patrocinador, e o bloqueio só valia com as regras OAK ligadas).
* **Checkpoint quinzenal completo (6.4)**: status (avanço, saúde e previsão de término, que atualiza a previsão da iniciativa), entregas, marcos em risco, riscos com ação prevista, impedimentos, até 3 próximos passos com responsável e pedido de decisão do Comitê.
* **Solicitante informado a cada checkpoint (5 e 6.4)**: marcado por padrão, grava acompanhamento público nos chamados de origem abertos (o GLPI avisa o requerente por e-mail) e avisa o requisitante do TAP no Meu Painel.
* **Book VMO mensal à diretoria (6.7)**: nova rotina `vmobook` envia, no início do mês, o PDF do mês anterior por e-mail aos destinatários escolhidos em Configuração → Book VMO mensal (iniciativas confidenciais ficam fora do anexo), com aviso no Meu Painel. Botão "Enviar o Book agora".
* **Decisão de ajuste ou reforço volta ao plano (6.5)**: registrar no Comitê uma decisão "Ajustar" ou "Reforçar" cria a tarefa na aba Tarefas da iniciativa, com o responsável e o prazo da decisão.
* **Resultado da mensuração (6.6)**: encerrar exige o valor alcançado do indicador e se o benefício foi obtido (sim, parcialmente, não), com avaliação; a ficha mostra partida, meta e alcançado. O resultado vai ao solicitante (acompanhamento no chamado de origem e Meu Painel) e ao Comitê (item em decisões em aberto para ciência, com o gestor como responsável).
* Ficha: departamento editável no Brainstorm e botão Excluir (exclusão lógica, auditada).
* Novo teste `tests/procedimento.php` (transação desfeita).

## 0.4.0 — 2026-11-29

* **Pronto para produção com a Central de Ajuda**: novo cartão do VMO no Portal OAK pelo gancho `ajuda_apps` (atalhos Iniciativas, Requisições de iniciativa e Comitê). As ideias enviadas no portal continuam chegando sem chamado (`Intake`).
* **Origem das requisições** (Configuração → Requisições de iniciativa): padrão "Ideias do Portal OAK + chamados das categorias escolhidas" (sem escolha, vale a categoria "Requisição de inovação" da Central, com subcategorias). Vale para a tela de Requisições, o Dashboard, a Nuvem de Palavras, a lista de chamado de origem e o escalonamento de requisição parada. A opção "Todos os chamados abertos sem iniciativa" mantém o comportamento anterior.
* **Instalação limpa**: a única carga inicial é o mapa estratégico OAK (4 perspectivas e 20 objetivos, `StrategicMap`), e só quando o catálogo está vazio. Nenhum dado de exemplo é criado; o VMO não cria mais o cartão "Nova iniciativa" no autoatendimento nativo do GLPI (a desinstalação ainda remove o que existir).
* **Departamentos**: cadastro com "Subordinado a" (hierarquia) e listas suspensas nos campos de área (Áreas envolvidas, requisitante do TAP, partes interessadas, mudanças e aceite), com "Outro" digitado; o responsável do departamento recebe status report e termos. **Categorias de iniciativa** no catálogo. Listas vazias avisam onde cadastrar.
* **Ficha da iniciativa no padrão OAK**: abas curtas com ícone, um indicador de saúde, "Mudar situação" no cabeçalho, botões no rodapé dos cartões, formulários "Novo…" recolhidos, anexos recolhidos, Iniciação em blocos (Responsáveis/Datas/Progresso), TAP com seções numeradas e gestor, patrocinador, requisitante e acompanhante pelo campo de usuário nativo do GLPI (com busca).
* **Priorização**: notas por cartões 1/3/5 com a descrição de cada nível, medidor do score com as faixas, posição no portfólio e composição por critério, recalculados na hora; filtro de renúncia com chaves Sim/Não. Coluna **Score** no portfólio (tabela agrupada e lista); subtítulo do portfólio diz que a divisão é por perspectiva.
* Correções: progresso manual aparecia como "80.000" e era lido como 80 mil (não deixava salvar a Iniciação); "Novas requisições (48 h)" do Dashboard ignorava o filtro de data quando havia chamados já ligados a iniciativas.

## 0.3.4 — 2026-11-26

* **Prazo das tarefas no Escalations**: toda tarefa com prazo, não concluída nem cancelada, é acompanhada pelo motor do Escalations (`Api::track`). Ao consumir 80% do prazo (configurável) o responsável recebe pop-up; aos 100% abre o escalonamento `tarefa_prazo` para o **Gestor do VMO** (novo campo em Configuração → Escalonamento). Ao salvar o gestor, o VMO cria/atualiza no Escalations a hierarquia "VMO — Gestor do VMO" (nível 1: gestor, pop-up + e-mail + app) e a regra aos 100%. Concluir, cancelar ou tirar o prazo encerra o acompanhamento.

## 0.3.3 — 2026-11-26

* **Pop-ups pelo Escalations nas ideias do Portal**: ideia nova avisa o time do VMO (quem pode registrar iniciativas na entidade) em pop-up, além de Meu Painel; ao registrar a iniciativa ou encerrar a ideia, quem enviou recebe pop-up com o resultado (código da iniciativa ou motivo). Usa `Escalations\Api::notify()` só se o Escalations estiver ativo.

## 0.3.2 — 2026-11-26

* **Nuvem de Palavras com as ideias do Portal**: a nuvem e as estatísticas das Requisições passam a juntar os chamados abertos sem iniciativa e as ideias do Portal OAK ainda sem triagem (`TicketWords::openIntakes()`). Filtros "chamados" e "ideias do Portal", cartão "Por origem", contagem de ideias, e na lista da palavra as ideias aparecem com o selo Portal e o botão Registrar iniciativa.

## 0.3.1 — 2026-11-26

* **Ideias do Portal (sem chamado)**: pedidos de iniciativa vindos do Portal OAK / Central de Ajuda entram direto no VMO (tabela nova `intakes`, classe `Intake` com entrada pública `Intake::submit()`). Em **Requisições de Iniciativa** aparecem no grupo "Ideias do Portal", acima dos chamados: a gaveta mostra a ideia (problema, proposta, ganho, área, prazo e a conversa com o assistente), **Registrar iniciativa** abre o formulário preenchido (nasce na Captura, ligada ao pedido; o TAP usa quem enviou como requisitante) e **Encerrar** pede o motivo, que quem enviou vê. O time do VMO (quem pode criar iniciativas na entidade) recebe aviso em Meu Painel; o Dashboard conta as ideias em "Novas requisições"; ideia sem triagem além do prazo vira o escalonamento `ideia_parada` (Escalations).

## 0.3.0 — 2026-11-23

* **Escalonamento**: integração opcional com o plugin Escalations (10 situações críticas; ver README). Configuração → Escalonamento e botão Escalonar agora.
* **Requisições**: botão **Nuvem de Palavras** (palavras dos chamados abertos sem iniciativa, em nuvem colorida, com filtro de novos e de alertas) e aba **Estatísticas** (termos, temas juntos, semanas, espera, prioridade, solicitantes). Na ficha, o chamado de requisição é escolhido numa lista dentro do campo, com os mais parecidos primeiro.
* **Ficha reorganizada por etapas**: Registro de Brainstorm (com chamado de requisição) → Planejamento Estratégico (cartão "Definição de Critérios Estratégicos", sem Ciclo OKR, Linha de base e Indicador impactado) → Iniciação e Alinhamento (TAP completo, registro das partes interessadas, departamentos e equipes) → Tarefas (cronograma, lista, RACI e dependências) → Monitoramento e Controle (status report, riscos por tarefa/entrega, requisição de mudança de implantação, checkpoints) → Custos → Documentação → Encerramento e Transição (termo de aceite, lições aprendidas, termo de encerramento). "Mudar situação" fica recolhido no alto de todas as etapas.
* **TAP no modelo de mercado**: composto ao formalizar a oportunidade; a data e hora do envio aparecem antes de enviar; ao enviar, uma fotografia do termo vai para o Comitê (tabela `records`, colunas novas em `charters`).
* Anexos em todas as etapas (vão para a Documentação, com a coluna Etapa) e nova tela **Fichas por etapa** (`front/stages.php`) para o Comitê, com cronograma, RACI, riscos, requisições, status reports e termos; o painel do Comitê lista os TAPs enviados.
* **TAP (Termo de Abertura do Projeto)**: nasce em rascunho com a iniciativa (quem demandou, quem acompanha, objetivo, escopo, entregas, início e prazo de entrega). É emitido sozinho quando a iniciativa entra em execução, ou à mão na nova aba **TAP**; avisa requisitante e acompanhante, registra acompanhamento no chamado de origem e gera o **Comunicado de início** imprimível (`front/charter.php`). Tabela nova `charters`.
* Nova aba **Cronograma e RACI**: barras do cronograma e matriz R/A/C/I por tarefa e pessoa, com conferência (um A e pelo menos um R) e sugestão automática. Tabela nova `raci`.

## 2026-11-15

* Nova aba **Documentação** na ficha da iniciativa: anexa vários arquivos (PDF, Word, Excel, PowerPoint, texto, imagem; até 20 MB) a qualquer momento, com baixar e remover (mesmo armazenamento das atas, tipo `doc`).
* Fases e campos da planilha OAK: catálogos de perspectivas, objetivos e donos executivos, notas de priorização com pesos, filtro de renúncia, limite de iniciativas em execução por dono.
* Requisições de Iniciativa a partir de chamados (gaveta de resumo, "NOVO" piscando) e ata do brainstorm em anexo.
* Comitê: painel executivo, checkpoints quinzenais, ata de decisões, atas em anexo, farol calculado.
* KPIs de performance e book PDF "KPI's VMO".
* Dashboard: novas requisições, cartões de status de entrega e Roadmap de integração (todas as iniciativas, pelo novo campo Status de entrega: Em desenvolvimento, Desenvolvido, Em produção).
* Custos por valor/hora × horas; benefícios e riscos saíram da interface.

## 0.1.0 — 2026-11-08

Primeira versão: escopo P0 da especificação VMO SRS 1.0.

* Iniciativas: ciclo rascunho → análise → aprovada → execução → suspensa → entregue → mensuração → encerrada (rejeitada/cancelada), com justificativas, aprovação por outra pessoa e delegação com vigência.
* Baseline imutável com hash, solicitações de mudança e comparação entre revisões.
* Tarefas hierárquicas (5 níveis), marcos, progresso ponderado, dependências término→início com defasagem em dias úteis e exceções auditadas.
* Custos (previsão e real), estorno, CAPEX/OPEX, câmbio com data e fonte.
* Benefícios financeiros e não financeiros, alocação ≤ 100%, plano por mês, medição declarada × validada com revisões.
* Riscos, problemas e decisões; indicadores e metas; vínculos com chamados e projetos do GLPI.
* Dashboard executivo com detalhamento, relatórios (PDF, DOCX, CSV) a partir de snapshot reproduzível, avisos e pendências.
* Configuração (limites de saúde versionados, catálogos, departamentos, câmbio, delegações), diagnóstico e exportação sem segredos; aba de direitos em Perfis.
* Rotinas agendadas: avisos (atrasos, medições vencidas, aprovações) e retenção.
