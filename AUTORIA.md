# Autoria

## Autor

Gabriel Karing ([GabrielKaring](https://github.com/GabrielKaring) no GitHub).

## Contexto

Este repositório é o backend do Luxclin, plataforma de gestão de clínicas de estética, desenvolvida como projeto da Disciplina de Portfólio da Católica SC, em 2026. O frontend e o serviço de machine learning ficam em repositórios próprios.

## Originalidade

O código, os testes, a documentação e a configuração deste repositório foram produzidos para este projeto. As exceções são:

- **o ponto de partida:** o repositório nasceu do esqueleto de aplicação do Laravel (`laravel/laravel`, licença MIT), como o `name` do [composer.json](composer.json) ainda mostra;
- **as dependências de terceiros:** instaladas pelo Composer a partir das versões publicadas e fora do git (`vendor/` não é versionado). O código delas não é alterado; a única intervenção é a remoção, na instalação, dos serviços não usados do `aws/aws-sdk-php`, ver [LICENCAS-TERCEIROS.md](LICENCAS-TERCEIROS.md). Cada uma segue a própria licença, listada em [LICENCAS-TERCEIROS.md](LICENCAS-TERCEIROS.md).

## Licença

Todos os direitos reservados. O acesso é concedido só para leitura e avaliação, inclusive a avaliação acadêmica; qualquer outro uso depende de autorização por escrito do autor. O texto completo está em [LICENSE](LICENSE).

## Uso de assistente de IA

O desenvolvimento usa o Claude Code, assistente de programação da Anthropic, conduzido por um conjunto de agentes e travas mantido pelo autor (o processo está em [docs/metodologia.md](docs/metodologia.md)).

**O que o assistente faz:**

- lê o card e o código e monta o plano da tarefa, com os checkpoints;
- escreve o código de produção e os testes, em agentes separados;
- revisa o diff e roda os testes, em agentes que dão o veredito de cada checkpoint;
- sugere a mensagem de commit;
- abre o PR e redige a descrição quando o autor pede.

**O que fica com o autor:**

- escrever e aprovar o card no Jira e os critérios de aceite;
- aprovar o plano antes de qualquer código;
- decidir produto, escopo e exceções, inclusive quando o assistente para com uma pergunta;
- revisar o diff de cada checkpoint;
- fazer todo commit e push, decidir quando abrir o PR e fazer o merge.

O assistente não roda git de escrita. O autor responde por cada linha deste repositório.

Os commits não levam marca de coautoria do assistente, por regra do próprio processo: esta seção é o lugar onde o uso é declarado.
