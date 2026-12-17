# Webhook ponta a ponta

Receber uma notificação eram três chamadas costuradas à mão: verificar a
assinatura, ler os eventos e, quando o evento não traz o estado, consultar a
cobrança. A costura mudava por gateway, e a ordem entre as três ficava a cargo
de quem integrava. `inbound()` faz as três, nessa ordem, e devolve o estado.

[← voltar à documentação](README.md)

```php
use PHPay\Exceptions\SignatureMismatchException;

try {
    $recebidos = $phpay->inbound(file_get_contents('php://input'), getallheaders())
        ->withSecret($segredoDoWebhook)
        ->receive();
} catch (SignatureMismatchException) {
    http_response_code(401);
    exit;
}

foreach ($recebidos as $recebido) {
    if ($recebido->status()?->isPaid()) {
        liberarPedido($recebido->event->resourceId);
    }
}
```

Cada item é um `Received`, com o `event` que chegou, o `payment` quando houve
consulta, e `status()`, que lê um ou outro.

## A ordem é o ponto

1. **Verifica primeiro, sempre.** Uma notificação forjada com um `resourceId`
   qualquer faria a aplicação gastar consulta no gateway, e no Inter o limite é
   de cinco tokens por minuto. Assinatura que não confere levanta
   `SignatureMismatchException` antes de ler qualquer coisa.
2. **Lê** os eventos, que é o mesmo [`webhookEvents()`](webhooks.md#lendo-o-que-a-notificação-diz).
3. **Consulta** só o que não trouxe estado, e só o que não é duplicado.

O corpo tem que ser o **cru**, como chegou: a assinatura é calculada sobre ele,
e reserializar o JSON muda o hash. Por isso `inbound()` recebe `string`, e não o
array decodificado.

## Gateway que não assina não passa calado

Efí e Inter (mTLS), Cielo e Pagar.me não mandam nada que a biblioteca consiga
verificar. Um verificador que devolvesse `true` por não ter o que checar seria
pior que nenhum, porque daria a impressão de ter. Então, nesses, `receive()`
**recusa** até alguém dizer por que a origem é confiável:

```php
$phpay->inbound($corpo, $headers)
    ->trustedBecause('mTLS no nginx')
    ->receive();
```

A biblioteca não confere a justificativa, porque não enxerga o seu proxy. Mas
ela precisa ser dita, e é de propósito que custa uma linha: é a linha em que
alguém percebe que o endpoint aceita qualquer coisa.

O contrário também é recusado. Num gateway que assina, `trustedBecause()` no
lugar de `withSecret()` levanta: ali a assinatura é a verificação, e pular ela é
o erro que esta entrada existe para impedir. E segredo para gateway que não
assina também levanta, porque não há o que conferir com ele.

| Gateway | Como confiar |
| --- | --- |
| Asaas, Woovi, Mercado Pago, PagBank | `withSecret()` |
| Efí, Inter, Cielo, Pagar.me | `trustedBecause()` |
| Rede, AbacatePay | não declaram leitura de webhook: `inbound()` levanta `NotImplementedException` |

No **Mercado Pago** a assinatura cobre o `data.id` da **query**, não o do corpo.
Passe a query com `withQuery($_GET)`. O PHP transforma `data.id` em `data_id` no
`$_GET`, e as duas grafias são lidas. Sem a query, vale o `data.id` do corpo, que
num pagamento é o mesmo valor. Se um dia divergir, a assinatura falha: ela nunca
passa por engano.

## A consulta mora no gateway

"Consultar" não é uma operação só, e por isso não é `findPayment($evento->resourceId)`:

| Gateway | O que a consulta usa | Quando devolve `null` |
| --- | --- | --- |
| Asaas | `payment.id` | evento que não é de cobrança (transferência, assinatura) |
| Woovi | `charge.correlationID` | Pix recebido sem cobrança |
| Mercado Pago | `data.id`, **só** se o tópico é `payment` | `merchant_order`, assinatura, chargeback |
| Cielo | `PaymentId` | notificação só com `RecurrentPaymentId`, que é a recorrência |
| PagBank | o `id` do **pedido** no corpo, não o da cobrança | — |
| Pagar.me | `data.id` em `order.*`, `data.order.id` em `charge.*` | chargeback, recebedor |
| Efí (Cobranças) | o token, trocado em `GET /v1/notification/{token}`; vale a cobrança da **última** mudança | token sem cobrança |
| Efí (Pix), Inter | o `txid` de um Pix recebido | Pix sem cobrança, devolução |

`null` é resposta, não falha: o evento é sobre algo que a consulta portável não
alcança. Nesse caso `status()` também é `null` e `isResolved()` é `false`. Trate
como "não pago", nunca como "pago". Consulta que falha levanta `ApiException`: é
leitura, e responder erro ao gateway faz ele reenviar.

Na Efí o token chega como formulário (`notification=...`), não como JSON, e os
dois são lidos. Um carnê pode trazer várias parcelas numa notificação só, e a
consulta devolve a da última mudança; para as outras, percorra
`charge()->notification($token)`.

`inbound()` só consulta quando o evento não trouxe estado. Para ter sempre o
estado atual, chame a consulta direto:

```php
$pagamento = $phpay->lookupEvent($evento);
```

## Notificação repetida

O gateway reenvia a notificação até receber um 2xx. Processada duas vezes, ela
libera o pedido duas vezes. Reconhecer a segunda exige memória entre
requisições, e a biblioteca não tem estado de propósito. Então a memória é sua,
atrás de dois métodos:

```php
use PHPay\Webhooks\{Received, SeenEvents};

final class NotificacoesVistas implements SeenEvents
{
    public function has(string $key): bool { /* SELECT na tabela */ }
    public function remember(string $key): void { /* INSERT com chave única */ }
}

$phpay->inbound($corpo, $headers)
    ->withSecret($segredo)
    ->dedupeWith(new NotificacoesVistas())
    ->handle(function (Received $recebido) {
        // só o que é novo chega aqui
    });
```

`handle()` pula as duplicadas e só chama `remember()` **depois** que o handler
terminou. Se o handler lança, a exceção sobe, o endpoint responde erro, e o
reenvio do gateway é processado em vez de ser tomado por duplicado. Com
`receive()`, as duplicadas voltam marcadas em `$recebido->duplicate`, sem
consulta, e lembrar fica com você.

A chave é `Event::key()`, o id da **notificação** prefixado pelo gateway, e não
o `resourceId`: a mesma cobrança recebe vários eventos.

| Gateway | O que identifica a notificação |
| --- | --- |
| Asaas | `id` do evento, que o Asaas mantém no reenvio |
| Pagar.me | `id` do hook, o mesmo que o módulo oficial deles usa para deduplicar |
| Mercado Pago | `id` da notificação. A documentação não diz se ele se mantém no reenvio: se não se mantiver, o reenvio passa como novo |
| Woovi | `correlationID` com o `event`, a chave que a própria Woovi recomenda |
| Efí (Pix), Inter | o `endToEndId` do Pix; na devolução, o `rtrId` **com o status** |
| Efí (Cobranças), PagBank, Cielo | nada: a chave é `null`, e nada é deduplicado |

A devolução leva o status na chave porque ela é notificada duas vezes de
verdade: em processamento e depois concluída, com o mesmo `rtrId`. Com o id
sozinho, a segunda passaria por reenvio e a devolução concluída se perderia.

Na **Efí de Cobranças** o token parece um id e não é: a Efí diz que ele é o
mesmo durante todo o ciclo de alterações da transação. Usado como chave, o
pagamento seria tomado por reenvio da notificação de criação.

Onde o gateway não manda id, a biblioteca não inventa um. Derivar a chave do
conteúdo trataria duas mudanças legítimas iguais como uma só.

O erro possível em cada linha da tabela é para o lado seguro: uma chave que não
se mantém no reenvio deixa de deduplicar, mas nunca descarta uma notificação
nova.
