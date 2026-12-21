<p align="center">
  <img src="public/brand/logo-square.png" alt="Logo do Beabá" width="160">
</p>

# Beabá

Sistema de gestão escolar das unidades mantidas pelo Centro Técnico Juvenil de Jarudore. O projeto reúne cadastro institucional, organização acadêmica, diários, vida escolar, documentos oficiais, comunicação e auditoria em uma aplicação Laravel multi-escola.

O Beabá substitui gradualmente bases legadas sem reproduzir sua estrutura: os dados importados preservam a origem e os identificadores antigos, mas passam a integrar um modelo relacional, auditável e organizado por escola.

## Estado atual

O sistema está em uso e contempla o ciclo escolar completo:

1. cadastro de escolas, pessoas e vínculos;
2. configuração do ano letivo, calendário, períodos e critérios;
3. criação de matrizes, componentes, turmas e horários;
4. matrícula e movimentação dos estudantes;
5. atribuição de docentes e operação dos diários;
6. consolidação de períodos e cálculo do resultado anual;
7. emissão e verificação de documentos oficiais;
8. fechamento e auditoria do ano letivo.

Unidades atendidas inicialmente:

- **Liceu Pedagógico São Francisco de Assis**, em Jarudore, Poxoréu-MT;
- **Lar São Domingos Sávio**, em Naboreiro, Rondonópolis-MT;
- **Escola Laura Vicuña**, em General Carneiro-MT, com salas anexas em Barra do Garças-MT.

O Centro Técnico Juvenil de Jarudore é a mantenedora, e a Operação Mato Grosso participa como parceira institucional.

## Stack

- PHP 8.4;
- Laravel 13;
- Livewire 3 e Rappasoft Laravel Livewire Tables;
- Laravel Socialite para autenticação Google;
- integração REST com o Google Workspace Admin SDK para provisionamento opcional de contas;
- Laravel Excel para exportações;
- Dompdf para documentos oficiais;
- Bootstrap 4/SB Admin 2 e estilos próprios na interface administrativa;
- Tailwind CSS 4 e Vite 7 no pipeline de assets;
- SQLite como padrão local e banco configurável por ambiente;
- PHPUnit 12.

## Modelo de domínio

O núcleo separa conceitos que não devem ser confundidos:

- **Pessoa**: identidade civil, contatos e dados institucionais;
- **Usuário**: credencial autenticada pelo Google;
- **Vínculo**: papel que uma pessoa exerce, globalmente ou em uma escola, com vigência;
- **Ano letivo**: calendário e regras acadêmicas de uma escola;
- **Matriz/curso**: organização curricular, etapa e carga horária;
- **Turma**: oferta concreta de uma ou mais matrizes;
- **Matrícula**: vínculo do estudante com a turma e suas matrizes;
- **Período avaliativo**: intervalo, avaliações, recuperação e fechamento;
- **Diário**: frequência, conteúdo e notas de um componente da turma;
- **Histórico escolar**: trajetória consolidada do estudante por etapa de ensino.

Uma pessoa pode exercer vários papéis e participar de escolas diferentes. Uma matrícula pode reunir matrizes paralelas e até componentes provenientes de anos letivos distintos, como ocorre na formação geral básica combinada com itinerário técnico.

## Perfis e acesso

Papéis disponíveis:

- **Administração**: acesso global e manutenção estrutural;
- **Gestão**: direção, coordenação ou secretaria no escopo de suas escolas;
- **Docência**: horários e diários dos componentes atribuídos;
- **Equipe escolar**: colaboradores sem atribuições de gestão;
- **Estudante**: consulta dos próprios horários, diários e documentos.

Regras principais:

- não existe autocadastro público;
- o login usa Google Workspace e restringe o domínio por `GOOGLE_ALLOWED_DOMAIN`;
- a sessão termina após duas horas sem atividade ou ao fechar o navegador; não há opção de manter o usuário conectado;
- depois da implantação inicial, somente pessoas previamente autorizadas, ativas e com vínculo vigente acessam o sistema;
- o primeiro acesso pode criar o registro local de usuário, mas não cria permissão escolar;
- cadastros incompletos são direcionados para **Meu cadastro**;
- CPF e e-mail institucional são únicos;
- dados sensíveis possuem restrições de autoedição;
- a última Administração ativa não pode ser removida ou desativada;
- ações de Gestão são limitadas às escolas vinculadas;
- quando a pessoa possui mais de um papel ativo, o seletor ao lado do tema escolhe a visão persistida do sistema; menus, dados e permissões seguem apenas o papel escolhido. Se esse vínculo perder a vigência, o sistema usa o próximo papel ativo;
- a Administração pode retirar fechamentos, reativar anos inativos e alterar diários confirmados, matrículas e movimentações; bloqueios por estado acadêmico não impedem essas ações administrativas. As validações de integridade e a auditoria continuam aplicáveis.

O provisionamento de contas Google Workspace é opcional e depende de `GOOGLE_WORKSPACE_ENABLED` e das credenciais administrativas configuradas no ambiente.

A tela de conteúdos oferece uma lixeira em cada data, inclusive nas caixas vazias. O modal avisa que a exclusão remove o conteúdo e todas as frequências do mesmo diário e período. A operação é transacional, registra as exclusões na auditoria e não salva outros textos do formulário. A data deixa de aparecer nos editores e na previsão do diário. Em **Datas removidas deste diário**, é possível restaurar a disponibilidade do dia, sem recuperar os registros apagados. As permissões e os bloqueios de fechamento continuam aplicáveis.

## Cadastro e conformidade

O cadastro de pessoa mantém, conforme disponibilidade:

- nome completo e nome social;
- CPF, INEP, NIS e código legado da pasta;
- data e local de nascimento, nacionalidade e filiação;
- telefone, e-mails e endereço;
- participação em auxílio federal;
- contatos e responsáveis;
- ficha socioeconômica opcional, com RG, SUS, cor/raça, PCD, composição familiar, renda, Bolsa Família, alergias, transporte, retirada do estudante, autorização de imagem e benefícios por ano de referência;
- vínculos escolares e suas vigências.

Os nomes sociais que já estavam cadastrados foram limpos por migration; o campo continua disponível para novos cadastros quando necessário.

**Meu Cadastro** separa dados pessoais, contatos, endereço e ficha socioeconômica em abas. Cada usuário pode atualizar os próprios dados socioeconômicos; benefícios concedidos e seu ano de referência continuam sob responsabilidade da gestão. A troca de abas mantém os valores digitados, e a validação abre a seção do campo que precisa ser corrigido.

A data e a hora de atualização da ficha socioeconômica são registradas automaticamente a cada salvamento, inclusive quando os valores não mudam. Esse dado não aparece nos formulários e é apresentado no PDF no horário de Cuiabá.

Escolas possuem dados institucionais, CNPJ, INEP, atos autorizativos, contatos, endereço, logomarca e responsáveis por assinatura.

A central de **Conformidade** reúne bloqueios, avisos e atenções relativos a pessoas, responsáveis, vínculos, escolas, matrículas, estruturas acadêmicas e anos letivos. Documentos oficiais não são emitidos quando faltam dados indispensáveis da pessoa ou da escola, salvo fluxos que prevejam confirmação explícita para determinada pendência.

Todas as alterações relevantes usam trilha de auditoria com ator, papel, escola, ação, registro e valores anteriores e posteriores.

## Organização acadêmica

### Anos letivos e calendário

Cada escola mantém seus próprios anos letivos, que podem atravessar mais de um ano civil. O ano concentra:

- datas de início e término;
- quantidade mínima de dias letivos;
- frequência mínima e pontuação para aprovação;
- períodos avaliativos;
- calendário diário;
- matrizes, turmas e horários;
- aprovação, fechamento e reabertura controlada.

O calendário diferencia dias letivos, sábados, domingos, feriados, férias finais, recessos, estudos pedagógicos, conselhos de classe, marcos de períodos e outras ocorrências. Há validação da contagem de dias e emissão em PDF paisagem.

### Períodos, avaliações e recuperação

Em cada período avaliativo, a Gestão configura:

- nome, posição e intervalo de datas;
- quantidade, nomes e pesos das avaliações;
- forma de recuperação;
- permissão excepcional para docentes lançarem frequência e conteúdo fora dos limites do período.

A recuperação pode:

- compor a média como avaliação ponderada;
- substituir uma avaliação escolhida;
- substituir a menor nota;
- substituir a média do período quando produzir resultado maior.

Quando habilitada, a recuperação aparece como a última coluna de lançamento. Alterações de regra após o início dos lançamentos exigem confirmação e preservam as proteções contra perda acidental de resultados.

A média é arredondada para o múltiplo de `0,5` mais próximo. Conceitos, faixas de nota e critérios podem ter vigência, permitindo que mudanças futuras não alterem documentos de períodos anteriores.

### Matrizes e componentes

Matrizes representam cursos ou etapas e podem ser duplicadas. Componentes possuem área de conhecimento, carga horária, aulas semanais e período de oferta. A área é escolhida explicitamente no cadastro ou na edição do componente e se associa à Formação Geral Básica, ao Itinerário Formativo ou à Parte Complementar.

Em **Áreas curriculares**, a Administração pode rastrear os usos por escola, ano, matriz e componente, desvincular componentes e excluir áreas sem usos. A desvinculação preserva os componentes e seus registros acadêmicos.

O cadastro de áreas aceita um subtítulo opcional para os atos de credenciamento e autorização. Quando informado, acompanha o nome da área em tamanho menor nas telas e nos documentos. Alterações aparecem nas próximas visualizações e emissões, inclusive de históricos já vinculados, sem modificar notas, resultados, cargas horárias ou matrizes. Sem subtítulo, aparece somente o nome.

O cadastro da escola mantém o texto institucional padrão do papel timbrado e aceita textos opcionais específicos para Ensino Fundamental e Ensino Médio. A emissão identifica a etapa pela matrícula, turma, matriz ou histórico; campos vazios usam o padrão. Matrículas do Médio com itinerário técnico continuam usando o texto do Médio. Documentos que abrangem as duas etapas exibem seus textos identificados quando diferentes, sem repetir textos iguais. Documentos gerais usam o padrão. A configuração é por etapa, sem vigência por ano letivo.



As áreas da BNCC são separadas por etapa: Fundamental usa Linguagens, Matemática, Ciências da Natureza e Ciências Humanas; Médio usa os nomes correspondentes com Tecnologias e Ciências Humanas e Sociais Aplicadas. Os seletores e a validação impedem associações entre etapas, inclusive em históricos recebidos, na troca da etapa da matriz e na renomeação de áreas já usadas. Importações convertem apenas equivalências conhecidas. `php artisan curriculum:reconcile-stage-areas` faz diagnóstico por contagens, sem dados de estudantes; `--apply` corrige as associações conhecidas em transação, com auditoria, preservando IDs, notas, faltas e cargas horárias.

No Ensino Médio, o sistema separa:

- **Formação Geral Básica**;
- **Itinerário Formativo**, inclusive Educação Profissional e Tecnológica.

O nome do itinerário e a regulamentação do curso técnico são mantidos na matriz e refletidos nos documentos acadêmicos. A carga horária calculada usa:

```text
semanas anuais = dias letivos previstos ÷ 5
semanas de oferta = semanas anuais × períodos de oferta ÷ total de períodos
carga horária = aulas semanais × minutos da hora-aula × semanas de oferta ÷ 60
```

Para 200 dias letivos e quatro períodos, uma oferta de dois períodos considera 20 semanas. O cálculo respeita a interseção dos períodos da matriz e do componente. Uma carga horária informada manualmente prevalece sobre o cálculo.

### Turmas, docentes e horários

Turmas podem reunir mais de uma matriz ativa. A atribuição de docentes titulares e substitutos pertence à turma/componente, permitindo equipes diferentes para turmas que usam a mesma matriz.

O resumo da turma mostra os estudantes matriculados, em ordem alfabética, com acesso à listagem completa. Turmas de anos fechados são identificadas como **encerradas**. Nas listagens que permitem consulta histórica, turmas que deixaram de ser operacionais ficam visíveis apenas para a Administração; uma turma técnica com matriz ativa e estudantes ainda em curso continua operacional mesmo quando seu ano letivo de origem está fechado.

Os horários possuem versões com vigência, matriz semanal, intervalos e cores consistentes por docente. Podem ser impressos por turma, ano letivo, professor ou estudante.

### Matrículas e movimentações

O módulo de matrículas é independente da tela do ano letivo. Ele suporta:

- matrícula em uma ou mais matrizes da turma;
- transferência e reversão de transferência;
- cancelamento e reversão de cancelamento;
- reclassificação;
- rematrícula após transferência;
- transcrição, por escola, período e componente, das médias, aulas e faltas da ficha recebida de outra instituição;
- ficha de matrícula e central de documentos.

Para nova matrícula, o estudante deve estar ativo, possuir os dados obrigatórios, ter vínculo de estudante na escola e selecionar matriz ativa.

O **atestado de transferência** pode ser emitido antes de efetivar a movimentação; a emissão do PDF não altera a situação da matrícula. Quando a transferência ou a reclassificação é efetivada, o resultado final correspondente é registrado. Uma transferência com data retroativa limita notas e faltas da matrícula antiga até a data de saída, mesmo que existam lançamentos posteriores.

Se o estudante retornar no mesmo ano e série, o boletim, a ficha individual e o atestado de frequência da matrícula nova reúnem os registros anteriores da rede, os resultados transcritos da escola de origem e os lançamentos após o retorno. A ficha externa pode ser cadastrada mesmo para períodos avaliativos anteriores à data da nova matrícula; resultados já registrados na rede não devem ser transcritos novamente. O procedimento para a secretaria, com capturas das telas, está em [Aluno veio de outra escola no meio de um período letivo. O que fazer?](docs/tutorial-aluno-outra-escola.pdf).

## Diários e frequência

Os diários são gerados por turma e componente. Docentes podem:

- lançar frequência por aula e por data;
- registrar o conteúdo ministrado;
- lançar notas nas avaliações configuradas;
- consultar o período ou o ano;
- confirmar o diário ao concluir o período;
- imprimir diário e lista de chamada.

Na lista compacta **Meus diários**, cada componente mostra duas barras com aulas registradas, total previsto e percentual, um semáforo com ícones, data de encerramento e contador de inconsistências. Os critérios de cálculo, aulas em atraso e pendências por bimestre ficam recolhidos em detalhes acessíveis pelo teclado. A previsão considera o horário e o calendário letivo quando as versões de horário cobrem todo o intervalo do componente e completam sua grade semanal. Horários iniciados no meio do ano, encerrados antes do fim ou com grade incompleta usam a referência da matriz para o intervalo completo; essa origem fica explícita nos detalhes. Sem horário, também se usa a carga horária da matriz e a duração da aula. Sem matriz suficiente e com horário parcial, o sistema informa que a previsão anual está indisponível. As barras contam apenas aulas com datas até hoje; registros futuros aparecem separados nos detalhes e passam a contar na data da aula. Um conteúdo cobre as aulas daquele dia, conforme o horário ou a frequência registrada. As cores acompanham o tema, e os valores permanecem legíveis sem depender das cores. A contagem de inconsistências separa dias com frequência sem conteúdo, conteúdo sem frequência e notas pendentes de períodos encerrados, com atalhos para os bimestres. Notas da ficha de origem são reconhecidas, e avaliações de períodos ainda em andamento não geram essa pendência na lista.

O semáforo considera a data da última aula registrada em conteúdo e frequência, separadamente. Durante o ano letivo, ambos com datas de até dez dias atrás mantêm o diário **Regular**, inclusive quando a distribuição estimada da carga aponta uma diferença. Lançamentos futuros e a edição de aulas antigas não renovam essa janela. Sem lançamentos recentes, a diferença entre aulas registradas e previstas orienta **Atenção** ou **Crítico**, com intensidade crescente em relação à data final do **ano letivo**. Após essa data, o total previsto precisa estar registrado, mesmo que haja uma aula recente. As barras mantêm os totais e percentuais, e os detalhes mostram as últimas datas, inconsistências e pendências. As cores e o fundo do cartão acompanham o tema. Sem previsão, registros recentes ainda permitem situação Regular; sem dados para avaliar, o indicador permanece neutro.

Gestão e Administração podem acompanhar pendências, enviar alertas, corrigir registros, reabrir diários e consolidar períodos. A Administração visualiza anos letivos de todas as escolas, inclusive inativos, com filtro por ano. O filtro de componente reúne nomes iguais e encontra os diários correspondentes nas diferentes turmas. Frequência sem conteúdo, ou conteúdo sem frequência, é sinalizada como inconsistência.

Quando existe horário, as datas seguem os dias e aulas previstos. Sem horário, permanece disponível a seleção manual, necessária em ofertas técnicas e especiais. Para docentes, o lançamento fora do intervalo do período é bloqueado por padrão e depende da liberação da Gestão no próprio período. A Administração possui permissão de alteração independentemente desses bloqueios de estado acadêmico.

Justificativas de ausência, inclusive atestados médicos, são registradas separadamente. As faltas permanecem no registro bruto, enquanto o cálculo de frequência efetiva considera as justificativas conforme a regra acadêmica adotada.

Os resumos e documentos de frequência respeitam o intervalo efetivo de cada matrícula. Faltas recebidas de outra instituição são cadastradas na ficha da escola de origem, sem modificar os diários dos professores.

## Consolidação e fechamento

Um período somente pode ser consolidado quando os diários obrigatórios estão confirmados e sem pendências. Reaberturas são controladas e exigem justificativa.

O resultado anual considera pontos acumulados, frequência mínima, recuperações aplicadas, situação da matrícula e regras vigentes da escola. Resultados de transferência e reclassificação são registrados como **Transferido** e **Reclassificado**; os resultados finais calculados ficam auditáveis. Uma matrícula aprovada de ano já fechado aparece como **Concluído** na Vida escolar, com saída no último dia letivo pertinente.

Antes do fechamento do ano, a conferência verifica calendário aprovado, períodos consolidados, resultados finais, dias letivos, turmas e matrículas. O fechamento bloqueia alterações acadêmicas sensíveis para os demais perfis. A Administração pode reabrir, reativar e corrigir o ano; a reabertura administrativa mantém os demais usuários em consulta.

## Vida escolar e históricos

A tela **Vida escolar** reúne matrículas, responsáveis, boletins, fichas individuais, frequência, desempenho, históricos, convalidações, documentos e movimentações.

Históricos recebidos de outras instituições aceitam estruturas flexíveis: anos, séries, fases, escolas, localidades, componentes do catálogo curricular, formações, áreas, notas ou conceitos, frequência, carga horária, resultados e observações.

O histórico unificado é separado por etapa — Fundamental, Médio ou Técnico — e combina, quando pertinente:

- registros cadastrados manualmente;
- dados consolidados das matrículas no Beabá;
- Formação Geral Básica;
- Itinerários Formativos cursados em matriz ou ano letivo paralelo;
- módulos e cargas horárias de cursos técnicos;
- atos legais e regularizações da vida escolar.

Na edição do histórico unificado, a secretaria lança séries cursadas em outras instituições sem precisar desfazer uma transferência. Todas as séries cursadas em escolas da rede são sincronizadas a partir das matrículas e exibidas para consulta, sem edição manual de notas, faltas ou resultados. A sincronização também ocorre ao abrir, editar ou emitir o histórico; uma matrícula reclassificada aparece com esse resultado.

Cada ano possui seu próprio bloco. No tipo **Detalhado**, componentes e notas pertencem àquele ano, e incluir ou remover um componente não altera os demais. Valores conflitantes no mesmo ano exigem correção antes de salvar.

No tipo **Global/AP**, a secretaria indica os **componentes de cada formação**, escolhidos do catálogo, e informa os **totais de horas por formação**: Formação Geral Básica é obrigatória; Parte Complementar e Parte Diversificada são independentes e devem ser marcadas quando existirem. No Médio, também é possível informar Itinerário Formativo. Cada parte possui sua ação de adicionar componentes; ao desmarcar uma parte, seus componentes deixam de ser incluídos no salvamento. A carga horária anual é a soma dos totais selecionados, sem multiplicação pela quantidade de componentes. As escolhas ficam vinculadas ao ano e reaparecem ao reabrir o histórico. Não são exigidas notas ou horas individuais nesse modo. Notas individuais antigas são preservadas, mas ficam ocultas nesse modo. Se um documento antigo tiver mais de uma formação sem discriminar suas horas, a divisão deve ser conferida no documento de origem; o sistema não distribui a carga automaticamente.

A página de históricos de cada estudante apresenta as etapas em linhas compactas, com cores do tema e acessos diretos à consulta, à edição dos anos externos e ao PDF quando o cadastro estiver completo. A atualização dos dados das matrículas ocorre automaticamente ao abrir a página, consultar ou emitir o histórico, preservando os lançamentos manuais; não há botão de atualização manual.

O menu **Administração → Áreas e componentes**, exclusivo de administradores, permite manter o catálogo que fornece as opções dos históricos. Os cadastros respeitam a etapa de ensino e distinguem Fundamental de Médio. Na inclusão e edição de componentes de uma matriz, seleciona-se o cadastro completo do catálogo: nome, formação e área acompanham o identificador escolhido e a etapa deve coincidir com a matriz. A formação fica vinculada à definição selecionada, mesmo quando a área tem outra formação padrão. Não há escrita livre nem combinação avulsa de nome e área. Todos os componentes cadastrados ficam disponíveis, sem opção de inativação. A lista respeita a etapa de ensino e as regras de seleção de áreas; áreas inativas já vinculadas podem ser mantidas na edição. O servidor confere a definição completa, inclusive na duplicação de matrizes; alterar campos enviados pelo navegador não altera a classificação selecionada. As opções de áreas e componentes nos formulários de matrizes e históricos aparecem em ordem alfabética, considerando acentos e mantendo nessa ordem as seleções antigas ou inativas. As áreas e os componentes de transcrições antigas também são incorporados ao catálogo, sem modificar notas ou cargas horárias. A coluna **Históricos** conta somente vínculos com históricos escolares. Em **Usos no histórico**, registros calculados pelo sistema abrem a consulta do componente; a ação de editar aparece para anos externos e abre o ano correspondente. Quando só existem séries do sistema, elas aparecem abertas no editor, e o cadastro de anos de outras escolas fica opcional. Referências antigas do catálogo são removidas somente quando o registro do sistema já possui outra referência compatível com seu nome e área atuais; notas, faltas, cargas horárias e séries permanecem intactas. O cadeado abre um modal com as matrizes vinculadas, identificando escola e ano letivo e oferecendo acesso direto à matriz para revisão. A lixeira, com confirmação em modal, fica disponível somente quando o componente não possui vínculos com matrizes nem com históricos, inclusive quando a matriz de origem já foi alterada ou removida. A exclusão exige ausência de uso. Registros sem etapa identificável permanecem no catálogo para classificação e não são oferecidos como componentes de uma etapa conhecida. A ação **Mesclar componentes**, exclusiva da Administração, reúne dois cadastros do catálogo, sejam de históricos externos ou de matrizes, permitindo escolher qual deles prevalece. A mesclagem exige a mesma etapa de ensino identificada, tanto nas opções da tela quanto no servidor, inclusive para referências sem matriz e independentemente do cadastro escolhido para prevalecer. Mesclagens já realizadas são preservadas. Componentes com o mesmo nome e áreas diferentes também podem ser mesclados; nome, área e formação ficam os do cadastro escolhido. Referências antigas marcadas como de matriz, mas sem vínculo direto com uma matriz atual, também podem ser mescladas: seus históricos adotam o cadastro escolhido, sem inferir nem alterar matrizes não vinculadas. Nome, área e formação do cadastro escolhido são aplicados aos componentes nas matrizes originais e aos históricos vinculados, com confirmação em modal. A etapa de cada matriz é preservada e a classificação precisa ser compatível com ela. Os componentes de cada matriz conservam seus identificadores, cargas horárias, períodos, turmas, diários e lançamentos de notas e frequência. Os cadastros de origem são retirados do catálogo e suas referências passam ao cadastro mantido. A edição direta pelo catálogo continua bloqueada para componentes de matrizes; a exclusão exige ausência de vínculos com matrizes e históricos. Os nomes anteriores ficam como referências para evitar duplicatas. Notas, faltas e resultados calculados pelo sistema são preservados. A troca da definição do componente na matriz, inclusive somente da formação, propaga a classificação aos históricos associados no próprio salvamento, sem recalcular notas, faltas, resultados ou cargas horárias. Registros do sistema mantêm a identificação do componente de origem; quando somente uma matriz muda, os demais anos são preservados. Projeções técnicas no Ensino Médio conservam sua formação nesse histórico. Edições do catálogo e renomeações de áreas também alcançam as transcrições vinculadas. Mudanças anteriores são conciliadas somente quando a auditoria comprova um destino único. Na listagem de áreas, **Ver usos** soma os componentes efetivamente vinculados a matrizes e a históricos, sem contar duas vezes o mesmo componente. A presença de definições sem uso no **Catálogo** não impede a exclusão: com zero usos, a Administração pode excluir a área e seus cadastros de catálogo sem uso, após confirmação em modal. Referências antigas de mesclagem dessa área são limpas, preservando os destinos, as matrizes e os históricos. Áreas e componentes compartilham a mesma navegação.

Nos históricos, o servidor valida a combinação de componente, formação, área e etapa em todos os formatos de envio, sem depender dos campos de controle do formulário. Classificações antigas podem ser conservadas somente nos anos em que já estavam registradas; novos vínculos exigem uma definição válida no catálogo. As importações de bases anteriores também exigem uma correspondência única no catálogo, pela etapa, área e nome: ausência ou ambiguidade interrompe a importação e desfaz as alterações da operação, inclusive com a opção de substituir a importação anterior. Não são criados componentes por aproximação. Para trocar a classificação usada em uma matriz, utiliza-se a edição do componente; a ação de retirar a área deixando o componente sem classificação foi removida.

Na tabela principal dos históricos da educação básica, **CHC** significa carga horária cursada, com legenda no documento. Anos ainda em andamento não exibem CHC. Fundamental e Médio apresentam totais previstos e cursados por formação; o Médio também discrimina os totais por ano. Anos em modo **Global** usam uma coluna unificada. O cabeçalho da matriz curricular se repete somente quando a tabela continua em outra página.

## Documentos

### Diferença entre os documentos do estudante

- **Boletim escolar**: documento de acompanhamento. Mostra identificação essencial, turma, período em andamento, notas, faltas, frequência, carga horária, situação da matrícula e resultado final quando já calculado.
- **Ficha individual**: registro anual completo. Reúne cadastro detalhado, dados da matrícula, todos os períodos, pontos, frequência, carga horária, justificativas, consolidação e resultado final.
- **Histórico escolar**: documento da trajetória. Consolida anos, etapas, instituições, currículos, resultados e cargas horárias para comprovação de estudos.

Os três mantêm Formação Geral Básica e Itinerário Formativo em blocos próprios, com apenas os períodos correspondentes a cada formação.

A ação **Ficha individual** da Vida escolar usa a matrícula mais recente, mesmo quando ela já foi transferida. A ficha é assinada pela direção e pela secretaria escolar; os nomes vêm dos vínculos da escola, quando cadastrados.

### Emissões disponíveis

O sistema emite, entre outros:

- fichas de pessoa e escola;
- calendário e matrizes curriculares;
- ficha de matrícula;
- ficha socioeconômica por estudante, com termo de concessão de benefícios, matrículas da escola emissora e espaços para assinaturas do responsável, direção e assistente social. A gestão completa os dados na seção recolhível do cadastro de pessoa e emite pela Central de Emissão ou pelo atalho na ficha da pessoa; campos não preenchidos permanecem não informados e benefícios só são assinalados para seu ano de referência;
- boletim escolar e boletins da turma;
- relatório individual de situação de notas e frequência, com pontos faltantes por componente e estimativa da margem anual de faltas em horas;
- ficha individual;
- histórico escolar por etapa;
- recibo de atividade voluntária, com pessoa, escola emissora, período e valor;
- diários, listas de chamada e espelho de notas;
- horários de turma, docente e estudante;
- atestados de frequência, inclusive mensais e por período;
- atestado de transferência;
- declarações de matrícula, escolaridade e conclusão;
- atas de resultados finais por turma;
- consolidação de resultados do ano letivo;
- relatório anual de frequência;
- relatórios de escolas, pessoas, vínculos e auditoria em PDF e Excel;
- documentos oficiais livres, produzidos em editor próprio;
- relatório de conformidade documental e acadêmica.

Os PDFs acadêmicos usam a fonte local **Atkinson Hyperlegible Next**, tamanho mínimo de 11px, papel timbrado, espaço para assinaturas e rodapé de autenticação. O rodapé compartilhado mantém o QR Code à esquerda e centraliza as informações institucionais, o código de verificação, a data e o responsável pela emissão.

Na **Central de Emissão**, a escolha do tipo antecede a busca do registro. A busca de pessoas alcança todas as pessoas visíveis para o perfil; a busca de turmas oferece filtros de escola e ano civil na mesma linha. Para perfis não administrativos, as turmas encerradas ou inativas não aparecem como opções de emissão. Os filtros e as opções apresentados dependem do documento escolhido.

O relatório **Situação de notas e frequência** é emitido por matrícula para a gestão da escola e administradores. Ele mostra os lançamentos atuais e os pontos restantes para a meta anual em cada componente. A tabela informa as horas de falta lançadas em cada componente. O resumo geral discrimina faltas lançadas, aulas abonadas pelos dias cobertos por justificativas e atestados, e faltas efetivas, também em horas. A margem estimada usa as faltas efetivas e a carga curricular prevista; a frequência mínima é avaliada para a matrícula inteira. Notas parciais e a margem podem mudar com novos lançamentos, e o resultado final registrado continua sendo a referência oficial. Enquanto a matrícula estiver ativa e não houver resultado definitivo, a situação apresentada é **Cursando**.

Nas novas justificativas de ausência, registre se houve apenas justificativa, abono autorizado ou compensação cumprida. Para abono ou compensação, informe o fundamento e a referência da comprovação. Abatimentos anteriores aparecem identificados para conferência da gestão. Nos cursos sujeitos ao piso de frequência, o cálculo aplica no mínimo 75%.

Em **Escolas → Editar → Dados para documentos**, indique se a escola usa livro físico ou digital. Na emissão com livro físico, informe a identificação do livro, a folha, o número, a data e o responsável conforme o lançamento em papel. Em **Secretaria Escolar → Livros de escrituração**, consulte as referências físicas já arquivadas e abra os livros digitais para históricos, certificados, diplomas técnicos, atas finais de turma, transferências e processos especiais. Os certificados de conclusão do Ensino Médio usam o livro da modalidade. A abertura de livro digital informa a numeração inicial e a referência do acervo anterior. O Beabá atribui a numeração no livro digital. Em ambos os meios, o acervo conserva o PDF original e a trilha de operações. [Resolução Normativa nº 018/2025 do CEE-MT](https://www.iomat.mt.gov.br/portal/edicoes/download/18265)

Use **Secretaria Escolar → Livros de escrituração → Registrar ato escolar** para termos de visita, transferências expedidas, reuniões administrativas e pedagógicas, eliminação de documentos, livro tombo, protocolo de remessa e recebimento e entrega de certificados e diplomas. Cada tipo tem campos e comprovantes próprios. Os registros institucionais têm acesso restrito à gestão da escola. O livro de eliminação registra atos já autorizados e preserva os arquivos do Beabá. [Portaria SEDUC-MT nº 486/2018, art. 5º, VI](https://www.iomat.mt.gov.br/portal/visualizacoes/html/15256/#e:15256/#m:1021117)

Em **Secretaria Escolar → Painel e arquivo**, selecione a escola para consultar o arquivo institucional, os prontuários dos estudantes, as pastas funcionais e a auditoria. O acervo guarda versões PDF em área privada e permite conferir, publicar documentos institucionais para a comunidade e exportar por ano. Consulte o [guia da Secretaria Escolar](docs/secretaria-escolar.md).

Ao arquivar o protocolo de entrega de um certificado ou diploma, confira o lançamento no livro próprio. A fila **Entregas a lançar no livro** inclui protocolos anteriores ainda pendentes e reaproveita o recibo e a comprovação de representação. Para documentos expedidos fora do Beabá, informe a referência de origem e anexe o protocolo assinado.

As prévias são temporárias e podem ser geradas várias vezes sem reservar numeração. No histórico, selecione a forma de assinatura ao registrar a versão definitiva. Nas matrículas, **Transferência recebida** e **Processo especial** permitem arquivar os comprovantes. A reclassificação exige resultado, justificativa, procedimentos, ata individual, súmula separada com identificação dos signatários e os demais comprovantes. O ano letivo encerrado também oferece **Registrar ata consolidada**, usando o livro de atas de resultados finais. Os demais PDFs da Central de Emissão, quando oferecem a escolha de assinatura, podem ser impressos ou enviados para assinatura externa pelo acervo **Assinaturas digitais**.

O diploma de técnico de nível médio e o certificado de qualificação profissional técnica exigem código e comprovante de conferência no SISTEC. Para o diploma, também são exigidos o ato autorizativo, o histórico técnico assinado e a comprovação de conclusão do Ensino Médio. Na forma subsequente, a secretaria já conferiu a conclusão do Ensino Médio na matrícula. Na concomitante, a secretaria confere a conclusão antes do diploma. Consulte o [vocabulário dos documentos escolares](docs/auditoria-documental-pdfs.md#vocabulário-dos-documentos-escolares). Quando a CIN foi conferida na ficha da pessoa, o Beabá usa o CPF como seu número. A emissão definitiva de certificados de cursos livres exige registro em livro. [Resolução nº 007/2023 do CEE-MT](https://www.iomat.mt.gov.br/legislacao/diario_oficial/download/37468) · [Resolução CNE/CP nº 2/2025](https://mecnormas.mec.gov.br/pesquisa/detalhar/8024/resolucao-cpcne-n-2-de-08-de-dezembro-de-2025) · [Portaria SETEC/MEC nº 58/2026](https://www.in.gov.br/web/dou/-/portaria-n-58-de-10-de-outubro-de-2026-741177750)

O prazo estadual de adequação de históricos, certificados e diplomas à Resolução Normativa nº 018/2025/CEE-MT vai até **28 de fevereiro de 2028**. [Portaria nº 070/2026 do CEE-MT](https://www.iomat.mt.gov.br/portal/edicoes/download/19443#page=42)

Assine com ICP-Brasil fora do Beabá e encaminhe o mesmo PDF de um signatário ao outro. A escola confere titulares, certificados e carimbos de tempo no validador e arquiva o relatório junto à via. Na entrega, registre a via entregue e anexe o protocolo assinado e, quando aplicável, o comprovante de representação. A tela do registro também permite arquivar vias em papel nas hipóteses aplicáveis, segundas vias e apostilamentos. [VALIDAR do ITI](https://validar.iti.gov.br/)

O livro pode ser consolidado para assinatura externa e exportado com os originais e registros de integridade. No cadastro da escola, **Dados para documentos** permite escrever a linha do cabeçalho em um campo comum ou em dois campos, um por etapa. A página **Atos autorizativos**, acessível pelo ícone no topo da edição da escola, reúne a publicação e a vigência usadas na conferência da emissão oficial. A consulta pública de autenticidade tem um link para o procedimento de emissão urgente. O comando `credentials:backup` gera uma cópia privada. A mantenedora responde pela transição do acervo físico, pela tabela de temporalidade e pelas cópias fora do servidor com restauração testada.

Em **Gestão escolar → Cadastros básicos → Substituições na gestão**, informe escola, cargo, pessoa, período e ato de designação. Direção, coordenação e secretaria passam para o substituto indicado durante a vigência, e cada PDF arquivado preserva os nomes daquela emissão.

Cada emissão oficial recebe código no formato:

```text
BEABA-XXXX-XXXX-XXXX
```

A consulta pública está disponível em `/documentos/verificar`. O código, a data, a pessoa emissora e os metadados necessários ficam registrados em `issued_documents`.

No editor de documentos oficiais:

- a nova emissão começa como **privada**, mas a pessoa emissora pode selecionar **pública**;
- a aba **Públicos** mostra os documentos das escolas visíveis ao usuário; **Meus** reúne seus documentos privados e os públicos que ele emitiu; **Todos** é exclusiva da Administração;
- documentos anteriores à introdução da visibilidade foram classificados como públicos;
- somente a Administração muda a visibilidade. Ao tornar um documento privado, ela escolhe explicitamente o usuário proprietário;
- o proprietário pode excluir seus documentos privados; somente a Administração pode excluir documentos públicos;
- **Reeditar** reaproveita o conteúdo para uma nova emissão, com outro registro e código;
- **Reemitir** abre a mesma geração para visualizar ou imprimir novamente, mantendo o código;
- a lista de documentos emitidos possui paginação e mostra código, data e responsável pela emissão.

O botão **Incluir página em branco no final** acrescenta uma página sem conteúdo, com o mesmo cabeçalho, rodapé e numeração. A última página entra no total de páginas do PDF. A opção pode ser desativada antes de emitir ou ao editar uma cópia.

O editor usa Summernote 0.9.1 (MIT), servido localmente em `public/template/vendor/summernote`, sem CDN. Permite tabelas, imagens PNG/JPEG, redimensionamento, descrição alternativa e desfazer/refazer. As imagens são incorporadas ao conteúdo salvo e ao PDF; reemitir mantém o arquivo original. Limites: 1 MB por imagem, 4096 pixels por lado, 8 megapixels e 4 MB de imagens por documento. O servidor valida as imagens e preserva apenas HTML e estilos permitidos, incluindo células mescladas e alinhamentos.

O editor também oferece cores e marca-texto, links clicáveis, tachado, sobrescrito/subscrito, linha horizontal, espaçamento por parágrafo e tamanhos de fonte de 8 a 36. Esses recursos são preservados no HTML salvo e no PDF. Detalhes da revisão documental estão em [docs/auditoria-documental-pdfs.md](docs/auditoria-documental-pdfs.md).

## Dashboard, comunicação e relatórios

O Início prioriza as tarefas da visão atual. A Administração acompanha o atendimento e os cadastros por escola. A Gestão consulta prazos, diários e acessos. A Docência abre as aulas do dia, a chamada, o conteúdo e os diários com pendências. Estudantes têm atalhos para horário, diário, boletim e vida escolar. A equipe escolar acompanha recados, agenda, mensagens e documentos pessoais. O calendário mensal e os aniversariantes da semana aparecem no Início e em **Calendário escolar**. Os gráficos da Administração e da Gestão ficam em **Indicadores**.

Em **Acesso dos docentes**, o resumo mostra quem precisa de acompanhamento e permite abrir as listas por situação. **Ver todos** exibe busca e, quando aplicável, filtro de escola. O indicador registra a última entrada no Beabá, com data e hora de Mato Grosso, e destaca quem está há mais de dez dias sem acessar. A Gestão consulta somente suas escolas e a Administração consulta todas as escolas ativas.

Recados podem ser cadastrados e editados, com público, vigência e destaque. O Início e o sininho mostram recados não lidos. **Recados recebidos** reúne os avisos vigentes e os já lidos. Os destaques ainda não vistos aparecem em um modal após o login. **Marcar como já visto** salva a leitura por usuário.

A auditoria apresenta nomes e descrições dos registros e agrupa ações consecutivas do mesmo usuário, tipo e contexto, com intervalo de até cinco minutos entre registros. Chamadas e avaliações distintas permanecem separadas. Cada grupo permite consultar os registros originais e os detalhes das alterações. O agrupamento é feito antes da paginação.

Relatórios administrativos aceitam busca e filtros respeitando o escopo escolar do usuário.

## Acessibilidade e interface

- interface em português do Brasil e italiano, com bandeiras em SVG para exibição consistente entre navegadores;
- paletas beathema, gov.br, Aurora, Instagram, TikTok, Gmail, Outlook, Windows 11 e Ubuntu selecionáveis no ícone de paleta, com símbolos próprios para identificar cada opção e preferência salva por usuário;
- luminosidade clara ou escura determinada automaticamente pela configuração do dispositivo, sem escolha manual; beathema e gov.br usam a base Aurora no modo escuro;
- identidade visual própria em cores, formas, sombras e fundos: Beathema orgânico com curvas e manchas de cor; gov.br plano e institucional; Aurora com luzes difusas e curvas assimétricas; Instagram com molduras em gradiente; TikTok angular com sombras duplas; Gmail suave com cápsulas e faixas de cor; Outlook com painéis retos e linhas de fundo. As variantes claras e escuras preservam a família selecionada; PDFs e documentos de impressão mantêm formatação independente do tema;
- tema gov.br inspirado no Design System de Governo, com fonte Rawline local e foco visível;
- Windows 11 inspirado no Fluent, com superfícies Mica, fundos azulados e controles discretamente arredondados; Ubuntu inspirado no Yaru/GNOME do Ubuntu 26.10, com laranja, berinjela, barra escura e botões em cápsula. Ambos acompanham automaticamente o modo claro/escuro do dispositivo;
- fonte local Atkinson Hyperlegible Next, sem dependência de Google Fonts;
- foco visível e link para pular ao conteúdo;
- navegação agrupada por contexto;
- menu lateral compacto por padrão no computador, com logo e ícones centralizados em uma faixa; revela os textos ao passar o ponteiro ou navegar pelo teclado, sobrepondo o conteúdo sem mudar sua largura. A passagem do mouse tem um breve intervalo para evitar aberturas acidentais e uma transição suave, desativada quando o dispositivo solicita movimento reduzido. O botão no topo aparece apenas no celular, como ícone para abrir o painel, que tem botão de fechar, fechamento por Escape e navegação pelo teclado restrita ao menu aberto;
- ícones com nomes acessíveis;
- escola do vínculo na barra superior exibida pelas iniciais das palavras principais, mantendo o nome completo na descrição ao passar o ponteiro;
- confirmações de ações e descrição de imagens do editor em modais acessíveis, sem caixas nativas de alerta do navegador;
- calendário com legenda e distinção visual dos tipos de dia, usando as cores do tema ativo;
- tabelas responsivas;
- botões de voltar, cancelar e hierarquia acadêmica recuperam a seção anteriormente aberta e os filtros/página presentes na URL do destino, na mesma aba; a memória é separada por usuário e visão do sistema, respeita links com seção explícita e prioriza a seção dos erros de validação;
- faixa colorida no topo durante envios de formulários e atualizações do Livewire, incluindo paginação, busca e filtros;
- prevenção de cliques repetidos na paginação enquanto a atualização está em andamento;
- cores, pesos e tamanhos voltados à legibilidade;
- suporte à navegação por teclado e leitores de tela.

Os arquivos e a licença da fonte ficam em `public/template/fonts/atkinson-hyperlegible-next`.

## Instalação local

Pré-requisitos:

- PHP 8.4 com extensões exigidas pelo Laravel e pelos drivers escolhidos;
- Composer;
- Node.js e npm;
- SQLite ou outro banco compatível configurado no ambiente.

Prepare o arquivo de ambiente e o banco SQLite antes da instalação automatizada:

```bash
cp .env.example .env
touch database/database.sqlite
composer run setup
```

O script instala dependências, gera a chave, executa migrations, instala pacotes JavaScript e compila os assets. Se outro banco for usado, configure as variáveis `DB_*` antes de executá-lo.

Para preparar manualmente:

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm install
npm run build
```

No Windows, substitua `cp` e `touch` pelos comandos equivalentes ou crie os arquivos manualmente.

Configuração mínima do Google:

```env
GOOGLE_CLIENT_ID=
GOOGLE_CLIENT_SECRET=
GOOGLE_REDIRECT_URI=http://127.0.0.1:8000/auth/google/callback
GOOGLE_ALLOWED_DOMAIN=ctjj.org
```

A URI cadastrada no Google Cloud precisa ser idêntica a `GOOGLE_REDIRECT_URI`.

Para provisionamento opcional do Workspace:

```env
GOOGLE_WORKSPACE_ENABLED=false
GOOGLE_WORKSPACE_CREDENTIALS_PATH=
GOOGLE_WORKSPACE_ADMIN_EMAIL=
GOOGLE_WORKSPACE_ORG_UNIT=/
GOOGLE_WORKSPACE_TEMPORARY_PASSWORD=
```

Nunca versione `.env`, credenciais JSON, senhas, tokens ou chaves privadas.

## Execução e qualidade

Ambiente completo de desenvolvimento:

```bash
composer run dev
```

Ou processos separados:

```bash
php artisan serve --host=127.0.0.1 --port=8000
npm run dev
```

Build de produção:

```bash
npm run build
```

Testes devem rodar em **PHP 8.4, dentro de container**, com SQLite em memória. A configuração está em `phpunit.xml`:

```env
APP_ENV=testing
DB_CONNECTION=sqlite
DB_DATABASE=:memory:
CACHE_STORE=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
MAIL_MAILER=array
```

Dentro do container preparado com as dependências do projeto:

```bash
php -v
php -r 'echo extension_loaded("gd") ? "GD habilitada\n" : "GD ausente\n";'
php -d memory_limit=4G artisan test
```

A extensão GD é necessária nos testes de PDF. Falhas de versão do PHP, extensões, memória ou permissões devem ser resolvidas no ambiente antes de serem tratadas como defeito da aplicação. Não usar a base de produção nos testes locais.

Formatação PHP:

```bash
./vendor/bin/pint
```

## Importação e manutenção de dados legados

As bases de origem usadas pelo importador ficam no armazenamento privado `storage/app/private` e não devem ser versionadas. `database/legacy` mantém apenas referências de estrutura e análise. O importador conserva `legacy_source`, `legacy_id`, `legacy_code` e metadados necessários para rastreabilidade.

Importação geral em uma base local descartável:

```bash
php artisan legacy:import --fresh
```

Comandos especializados existentes:

```bash
php artisan legacy:import-2026-diaries
php artisan legacy:import-2026-grades
php artisan legacy:import-diary-pdfs
php artisan data:normalize-title-case
```

Consulte `php artisan help <comando>` antes de executar opções de importação. Não use `--fresh` em uma base que deva ser preservada.

## Publicação

A branch principal é publicada no GitHub e aciona o deploy automático na Hostinger. Uma entrega só é considerada concluída depois de:

1. validar a alteração localmente;
2. sincronizar com o remoto sem descartar trabalho existente;
3. criar commit e enviar a branch;
4. aguardar o deploy automático;
5. confirmar em produção o commit ativo e a resposta da aplicação;
6. verificar o status das migrations;
7. executar migrations pendentes somente quando a alteração exigir e o deploy não as tiver aplicado.

O código da aplicação Laravel não deve ser editado diretamente no servidor de produção. Mensagens de commit devem ser escritas em português. As regras operacionais completas e a fonte de verdade para agentes estão em [AGENTS.md](AGENTS.md).

### Diagnóstico da Hostinger em redes que bloqueiam SSH

O workflow **Diagnóstico Hostinger** é executado automaticamente a cada push na `main`. Também pode ser executado manualmente pela aba Actions ou por `gh workflow run hostinger-diagnostico.yml --ref main`. O runner do GitHub estabelece a conexão SSH; o computador local usa somente HTTPS para consultar a execução. O diagnóstico aguarda até três minutos pelo commit esperado antes de verificar os demais itens, para acompanhar o deploy automático. Nas execuções automáticas, a operação é somente de leitura: consulta commit, arquivos modificados, PHP, migrations e presença do botão da chamada, além de verificar a resposta HTTP. As opções de manutenção continuam disponíveis apenas no acionamento manual.

As configurações ficam nos GitHub Actions Secrets `HOSTINGER_CONNECTION` (JSON de conexão) e `HOSTINGER_KNOWN_HOSTS` (chaves do servidor previamente verificadas). Nunca colocar esses valores no código. O cliente rejeita servidores com chaves desconhecidas. O workflow só executa na branch `main` e não aceita comandos livres. A opção `refresh_views=true` executa somente `php artisan view:clear` para renovar as telas compiladas, sem alterar dados. As opções `apply_visibility_migration=true`, `apply_private_owner_migration=true`, `apply_reclassification_migration=true`, `apply_social_name_cleanup=true`, `apply_attendance_justification_migration=true` e `apply_technical_program_details_migration=true` executam somente as migrations correspondentes, depois de confirmar o commit publicado. A opção de nomes sociais também confere a contagem antes e depois da limpeza. Use essas opções apenas se o deploy automático tiver deixado a migration específica pendente. A opção `invalidate_all_sessions=true` desconecta todos os usuários e invalida os tokens antigos de login; use-a somente mediante solicitação explícita. Alterações de código e banco continuam seguindo o fluxo de publicação e validação descrito acima.

### Verificação manual por SSH

Execute no terminal do seu computador:

```bash
./scripts/verificar-hostinger.sh
```

O SSH solicita a senha quando necessário; ela não aparece durante a digitação e não é armazenada pelo script. A verificação compara o commit em produção com o `HEAD` local, confere PHP 8.4 e migrations pendentes e consulta a resposta HTTP da página de entrada. Para verificar um commit específico, passe seu hash como argumento. O script retorna código zero somente quando todas essas verificações passam. Ele não publica código nem executa migrations. Consulte `--help` para configurar outro endereço ou caminho.

### Página institucional

A página pública de `ctjj.org` é independente do Laravel, cuja aplicação está em `/sge`. Sua fonte está em [site-institucional](site-institucional/README.md), com publicação manual por SSH/SFTP, cópia prévia fora do diretório público e substituição atômica dos arquivos. O deploy do Laravel não publica automaticamente essa página. Ela reúne unidades escolares, trajetórias em abas, documentos e referências externas, além do acesso ao Beabá e à verificação de autenticidade.

## Diretrizes de contribuição

- preservar o caminho de migração das bases antigas;
- nunca reescrever migrations já executadas em produção;
- respeitar o escopo por escola e as regras de autorização;
- manter alterações acadêmicas e documentos auditáveis;
- preservar os bloqueios de anos e períodos para os perfis restritos e as permissões administrativas explícitas;
- garantir código de autenticidade nos documentos oficiais;
- manter textos em português correto e UFs em maiúsculas;
- preservar acessibilidade, responsividade e identidade visual;
- adicionar ou atualizar testes para regras de negócio alteradas;
- nunca incluir segredos no repositório.

## Licença

Este repositório usa a licença MIT. Consulte [LICENSE](LICENSE).
