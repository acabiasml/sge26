# Secretaria Escolar e Arquivo Digital

## Diagnóstico e arquitetura

O Beabá usa Laravel 13 em PHP 8.4, Blade e Livewire. Em produção o banco é MySQL. Os testes usam SQLite em memória. O módulo integra os cadastros de pessoas, escolas, matrículas, anos letivos, matrizes e diários à expedição sem criar cópias desses cadastros.

A implantação reúne três frentes. A navegação da gestão concentra o painel, as pastas e os livros existentes. O acervo privado guarda os arquivos, as versões, os checklists e a trilha de consultas e operações. A expedição preserva a sequência, os termos, os protocolos, a assinatura e a validação dos fluxos existentes. O formulário de transferência expedida registra o ato no livro de transferências e arquiva seu comprovante.

A implantação cria quatro tabelas. Cada documento tem uma classificação e pode ter vínculos com pessoa, ano letivo, turma, matriz e componente. Cada PDF recebe número de versão e SHA-256. O download, a conferência e a exportação validam o hash. A substituição de um PDF suspende a publicação até a conferência da nova versão. A retirada de uso preserva as versões e registra quem tomou a decisão e o motivo.

O acervo aceita o ingresso manual de registros anteriores pelos fluxos usuais de escrituração e arquivamento. A etapa de digitalização dos originais em papel fica para uma implantação futura. A escola conserva os originais e documenta a destinação segundo sua tabela de temporalidade.

## Escrituração e fundamentos

| Livro | Fluxo no Beabá | Portaria nº 486/2018 |
| --- | --- | --- |
| Termos de visita | Registrar ato escolar e anexar termo | Art. 5º, VI, a |
| Transferências expedidas e recebidas | Lançar a expedição pelo livro e o recebimento pela matrícula | Art. 5º, VI, b |
| Atas de resultados finais | Registrar ata da turma ou ata consolidada do ano | Art. 5º, VI, c |
| Processos especiais | Registrar classificação, enturmação ou reclassificação pela matrícula | Art. 5º, VI, d |
| Certificados do Ensino Médio | Emissão e registro por modalidade | Art. 5º, VI, e. RN nº 018/2025, arts. 5º a 9º |
| Diplomas técnicos | Emissão por curso, com código e comprovação do SISTEC no fluxo próprio | Art. 5º, VI, f. RN nº 018/2025, arts. 5º a 9º |
| Entrega de certificados e diplomas | Arquivar protocolo e registrar no livro de entrega | Art. 5º, VI, g |
| Reuniões administrativas | Registrar ato escolar e anexar ata | Art. 5º, VI, h |
| Reuniões pedagógicas | Registrar ato escolar e anexar ata | Art. 5º, VI, i |
| Eliminação de documentos | Registrar a decisão já autorizada e anexar o termo | Art. 5º, VI, o |
| Livro tombo | Consultar e registrar a movimentação pelo número do bem | Art. 5º, VI, p |
| Protocolo de remessa e recebimento | Registrar remetente, destinatário, referência e comprovante | Art. 5º, VI, q |

As categorias de arquivo identificam na tela os artigos aplicáveis. A Portaria relaciona os prontuários no art. 5º, IV, as pastas funcionais no inciso V e o arquivo institucional no inciso VI. O inciso VII prevê a consulta do Regimento Escolar e do Projeto Político-Pedagógico pela comunidade. Os arts. 7º e 12 orientam a guarda permanente e o arquivo passivo. O art. 5º, VI, n prevê dez anos de guarda para diários. [Portaria SEDUC-MT nº 486/2018](https://www.iomat.mt.gov.br/portal/edicoes/download/15256)

A escrituração, o arquivamento e os atos escolares devem observar os arts. 72 e 73 da RN nº 009/2023. O checklist apoia a conferência dos documentos de matrícula e rematrícula dos arts. 80 a 82. A pendência no checklist é informativa. [RN CEE-MT nº 009/2023](https://www.iomat.mt.gov.br/portal/edicoes/download/17304)

A RN nº 018/2025 disciplina históricos, certificados e diplomas. Nos fluxos oficiais o Beabá registra a numeração, conserva o original e recebe o PDF assinado e as evidências de validação externa. A Portaria nº 070/2026 prorrogou o prazo de adequação até **28/02/2028**. A atribuição da escola de expedir documentos escolares está no art. 24, VII, da LDB. [RN CEE-MT nº 018/2025](https://www.iomat.mt.gov.br/portal/edicoes/download/18265) · [Portaria nº 070/2026](https://www.iomat.mt.gov.br/portal/edicoes/download/19443#page=42) · [Lei nº 9.394/1996](https://www.planalto.gov.br/ccivil_03/leis/l9394.htm)

Comprovantes de saúde, inclusive de estudantes, recebem proteção compatível com dados sensíveis. O acesso se limita à Administração e às pessoas em exercício na direção ou secretaria da escola, considerando substituições cadastradas. As consultas e exportações usam a visão ativa e a mesma regra. [LGPD, arts. 5º, II, 11, 14 e 46](https://www.planalto.gov.br/ccivil_03/_ato2015-2018/2018/lei/l13709.htm)

A Lei nº 12.682/2012 e o Decreto nº 10.278/2020 fundamentam a futura etapa de digitalização de documentos físicos. A impressão e a exportação atendem à rotina de guarda enquanto a mantenedora consulta o CEE-MT sobre a aplicação do art. 5º, III, da Portaria nº 486/2018 em conjunto com a RN nº 009/2023. A escola conserva os diários originais em papel. [Lei nº 12.682/2012](https://www.planalto.gov.br/ccivil_03/_ato2011-2014/2012/lei/l12682.htm) · [Decreto nº 10.278/2020](https://www2.camara.leg.br/legin/fed/decret/2020/decreto-10278-18-marco-2020-789857-publicacaooriginal-160146-pe.html)

## Rotina da Secretaria

1. Na visão **Gestão**, abra **Secretaria Escolar → Painel e arquivo** e selecione a escola. Use os indicadores para conferir PDFs pendentes, inconsistências, diários sem PDF associado e prazos de guarda. A contagem de pendências do checklist se refere aos itens marcados explicitamente pela Secretaria.
2. Abra **Livros de escrituração** para localizar o livro e consultar, imprimir ou exportar seus registros. Se a escola usa livro físico, informe a referência do lançamento em papel. Em livro digital o sistema atribui o número e a folha.
3. Para **Transferência expedida**, abra **Registrar ato**, selecione a opção e informe o estudante, a matrícula de referência, a etapa, a data, o destino quando conhecido e a identificação do documento expedido. Anexe o comprovante. Faça a movimentação da matrícula na tela de matrículas.
4. Abra **Arquivo institucional → Arquivar PDF** e selecione o tipo, a data e, quando aplicável, o ano, a turma e a matriz. Para Censo Escolar, escolha **Matrícula inicial** ou **Situação do Aluno**. Para consultar calendários, matrizes e atos já cadastrados, use os atalhos do arquivo.
5. Em **Prontuários de estudantes** ou **Pastas funcionais**, busque pelo nome, abra a pasta e revise o checklist. Para itens anuais, confirme o ano de referência. Para um item presente fora do arquivo, indique onde se encontra o original. Para um item não aplicável, indique o motivo. O cadastro da pessoa, o PDF associado e os registros oficiais disponíveis são acessíveis na pasta. A pasta de profissional desligado continua acessível à gestão autorizada.
6. Ao receber o PDF, abra o registro e baixe a versão atual para conferência. Indique **Conferido** ou descreva a inconsistência. Regimento, PPP, atos, calendários e matrizes podem ser publicados para pessoas com vínculo na escola. Antes de publicar, verifique o acesso previsto ao conteúdo e a presença de dados reservados.
7. Use **Nova versão** para atualizar o PDF. Consulte versões anteriores e responsáveis no histórico de operações. Em **Temporalidade e destinação**, registre referência, data de revisão e decisão de guarda. Para diários sem data informada, a referência operacional inicial é 31/12 do ano de referência mais dez anos. Essa data marca uma revisão. A retirada de uso conserva o acervo.
8. Na **Central de Emissão**, confira a prévia e siga a emissão oficial. Para históricos técnicos, cadastre uma vez no curso aprovado o perfil profissional e a prática ou estágio; o sistema reutiliza esses dados nos históricos dos estudantes e guarda uma cópia no documento emitido. Quando couber assinatura digital, encaminhe o mesmo PDF para todos os signatários e arquive a via e o relatório após conferir as assinaturas e os carimbos de tempo. Consulte os protocolos de entrega nos registros de origem. [VALIDAR do ITI](https://validar.iti.gov.br/)
9. Para o arquivo anual, selecione o ano no painel e exporte o ZIP. O índice relaciona os PDFs, as versões e os hashes. Guarde a exportação em ambiente institucional protegido. A exportação de livros fica na tela do próprio livro.

## Backup e recuperação

O comando `php artisan school-archive:backup` gera ZIPs AES-256 no disco privado em `school-archive-backups/`. O GitHub Actions dispara a rotina diária às 03h21 no horário de Mato Grosso e mantém o arquivo na Hostinger. Quando o cron do servidor chama `php artisan schedule:run`, o Laravel tenta executar às 03h. As duas rotinas compartilham o mesmo backup diário por escola. A opção `--school=ID` permite testar a geração para uma escola. `credentials:backup` continua responsável pela cópia dos livros e arquivos da expedição.

Os backups incluem PDFs, índice de metadados, checklists e eventos. Para recuperação, preserve também o banco de dados, as cópias dos livros e a chave da aplicação vigente na data da cópia. A senha do ZIP é o resultado hexadecimal de HMAC-SHA-256 aplicado ao texto `school-archive-backup-v1` com o valor integral de `APP_KEY` como chave, inclusive o prefixo quando presente. Mantenha a chave sob custódia da mantenedora e em local separado do backup.

A mantenedora deve copiar os backups para destino institucional fora do servidor. Em ambiente isolado, restaure um backup do banco do mesmo período e confronte IDs, caminhos e hashes com o índice antes de repor os arquivos no disco privado. Compare contagens de versões, checklists e eventos e confira o download autenticado. Preserve a trilha original ao recuperar arquivos e evite sobrescrever uma versão mais recente. Restrições, chaves e arquivos devem passar pelo exercício de restauração antes de a cópia ser considerada recuperável.

## Roteiro de validação funcional

- Acesse o painel com uma pessoa da gestão que tenha vínculo em duas escolas. Compare indicadores, pastas e livros. Entre na visão de docência e confira os atalhos e a consulta institucional.
- Arquive dois PDFs de teste em anos diferentes. Busque por título, nome da pessoa, turma ou arquivo e confira o resultado após a primeira página. Abra a ficha do arquivo e confira os vínculos.
- Publique um Regimento de teste. Confirme a consulta pela comunidade da escola, o bloqueio a outra escola e a suspensão da publicação ao enviar nova versão.
- Registre um comprovante médico e confira o acesso em direção, secretaria e coordenação. Exporte o ano com a visão da coordenação e confirme que o índice e os PDFs respeitam a restrição.
- Altere um item anual do checklist e confira dois anos diferentes. Cadastre um PDF de diário ligado ao componente e confira a contagem de diários sem PDF.
- Confira a referência do livro físico e a sequência do livro digital em uma transferência expedida. Compare com a movimentação na matrícula e o lançamento de transferência recebida.
- Gere a exportação anual e a cópia criptografada em ambiente de teste. Valide os hashes, o acesso autenticado e a leitura da cópia com a chave do ambiente.

## Documentos da oferta técnica e da matrícula

1. Em **Cursos técnicos → Editar → Documentos por turma**, escolha a turma e a oferta do ano letivo. Confira a autorização e arquive o ato publicado. Se a emissão ocorrer após a vigência original, arquive também o comprovante de continuidade dos estudos. A Central de Emissão tem um atalho para essa mesma tela.
2. Em **Matrículas da turma → Matrículas**, localize o estudante e abra **Forma de oferta**. Essa opção também está na conferência da turma. Confirme a subsequente apenas quando a secretaria tiver verificado a conclusão do Ensino Médio no ingresso. A oferta integrada depende da matrícula conjunta com o Ensino Médio e da autorização do curso.
3. Em **Central de Emissão → Turma e diário → Históricos e diplomas por turma**, registre o histórico completo de cada estudante. Recolha as assinaturas e arquive a via assinada no registro do histórico. Os fluxos individual e em lote localizam a via desta matrícula. A opção de PDF externo na emissão individual atende aos históricos mantidos fora do Beabá.
4. Confira o PDF da turma e os comprovantes individuais antes de registrar os diplomas. O registro guarda a referência à versão utilizada. Ao mudar o ato, a publicação ou a vigência, confira novamente os anexos no cadastro da oferta. Os PDFs das versões anteriores permanecem acessíveis nos registros que os utilizaram.
