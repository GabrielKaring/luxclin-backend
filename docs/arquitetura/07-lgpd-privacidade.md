# 7. Privacidade e LGPD: anonimização do titular

## Por que anonimizar em vez de apagar

Quando um cliente pede para excluir seus dados (um direito garantido pela LGPD), o pedido parece
simples: apagar o cliente e tudo que é dele. Mas na saúde existe uma obrigação que puxa para o
lado oposto — o prontuário do paciente **precisa ser guardado por muitos anos** (a norma do
conselho de medicina exige a retenção, hoje por 20 anos). Ou seja: apagar tudo desrespeitaria a
guarda obrigatória do prontuário; e manter o prontuário com o nome da pessoa desrespeitaria o
direito dela de ser esquecida.

A própria LGPD dá a saída para esse impasse: a **anonimização**. Em vez de apagar, tornamos a
pessoa não identificável — o registro clínico continua existindo, mas ninguém consegue mais dizer
de quem ele é. Um dado anonimizado deixa de ser um dado pessoal, então some da preocupação da lei
sem que o histórico médico seja destruído.

Por isso o luxclin **não apaga o cliente** num pedido de exclusão. Ele **anonimiza a pessoa e
mantém o conteúdo clínico**, agora sem dono identificável.

## O que some e o que fica

- **Some (ou vira placeholder):** nome, e-mail, CPF, telefone, data de nascimento, gênero,
  observações e os dados do responsável. A conta é desativada e fica registrado o momento em que a
  anonimização aconteceu.
- **Fica:** o prontuário e seus adendos. É o histórico clínico que a lei manda guardar — ele
  permanece, só que desligado da identidade da pessoa.
- **Também é removido:** as fotos clínicas. Uma foto identifica a pessoa de novo, então ela sai
  junto (o registro e o arquivo da imagem).

Registrar o momento da anonimização serve como comprovação de que o pedido foi atendido e evita
que a mesma pessoa seja processada duas vezes.

## Quem pede e quem executa

O processo tem dois passos, de propósito:

- **O cliente faz o pedido.** Ele registra a solicitação de exclusão, que fica pendente. Fazer o
  pedido não dispara nada sozinho.
- **Um administrador (ou dono da clínica) executa.** A anonimização não tem volta, então quem
  aperta o botão é sempre um responsável da clínica — não é algo que acontece automaticamente no
  instante do pedido. Um administrador só consegue executar pedidos da própria clínica.

## Como a execução acontece

Ao executar, tudo é feito de uma vez só (ou tudo, ou nada): as fotos são apagadas, o prontuário é
preservado, os dados pessoais do cliente são substituídos e o pedido é marcado como concluído,
guardando quem executou. Se qualquer etapa falhar, nada fica pela metade — não dá para acabar com
os dados pessoais apagados mas as fotos ainda no lugar, nem o contrário.

Duas proteções simples evitam erro:

- Pedir "anonimizar" sobre um pedido que era de outro tipo (por exemplo, de exportação) é
  recusado, com uma mensagem explicando a inconsistência.
- Reexecutar um pedido que já foi concluído também é recusado — a operação não é refeita.

## A outra metade: exportação (portabilidade)

O mesmo recurso atende outro direito do cliente: **receber uma cópia dos próprios dados**. Nesse
caso, o sistema apenas reúne os prontuários da pessoa e conclui o pedido, sem alterar nada — é só
leitura. Assim como na exclusão, quem pede é o cliente e quem executa é um administrador.

## Em uma frase

A pergunta que este módulo responde não é "como apagar o cliente", e sim **"como fazer a pessoa
desaparecer sem destruir o histórico clínico que a lei obriga a guardar"**. A anonimização é a
resposta — e cada dado que continua guardado precisa ser algo que não permita reconhecer o
titular.

---

*Referência de implementação (para quem for mexer no código): rotas em `routes/api/privacy.php`,
regra em `app/Services/Privacy/DataSubjectRequestService.php`, anonimização da PII em
`app/Repositories/Eloquent/ClientRepository.php`, campo `anonymized_at` na migration
`2026_07_17_000002_add_anonymized_at_to_users_table` e testes em
`tests/Feature/Privacy/DataSubjectRequestAnonymizeTest.php` (LUX-139).*
