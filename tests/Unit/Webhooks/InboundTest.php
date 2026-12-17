<?php

use GuzzleHttp\Psr7\Response;
use PHPay\Contracts\Capability;
use PHPay\Exceptions\{NotImplementedException, SignatureMismatchException, ValidationException};
use PHPay\Http\ClientFactory;
use PHPay\PHPay;
use PHPay\Support\{Gateway, PaymentStatus};
use PHPay\Webhooks\{Event, EventType, Received, SeenEvents};

/*
| A entrada única do webhook: verifica, lê e consulta, nessa ordem. O que
| importa aqui não é o caminho feliz, é o que NÃO acontece: nada é lido nem
| consultado antes de provar a origem, e gateway que não assina não passa
| calado.
*/

afterEach(function () {
    ClientFactory::stopFaking();
});

function inboundJson(array ...$corpos): array
{
    return array_map(static fn (array $corpo): Response => new Response(200, [], (string) json_encode($corpo)), $corpos);
}

function asaasNotificacao(string $id = 'evt_1', string $status = 'RECEIVED'): string
{
    return (string) json_encode([
        'id'      => $id,
        'event'   => 'PAYMENT_RECEIVED',
        'payment' => ['id' => 'pay_1', 'status' => $status, 'value' => 100.5],
    ]);
}

/**
 * memória de notificações em array, como uma aplicação faria numa tabela.
 */
function memoria(array $vistas = []): SeenEvents
{
    return new class ($vistas) implements SeenEvents {
        /** @param array<int, string> $vistas */
        public function __construct(public array $vistas)
        {
        }

        public function has(string $key): bool
        {
            return in_array($key, $this->vistas, true);
        }

        public function remember(string $key): void
        {
            $this->vistas[] = $key;
        }
    };
}

it('verifica, lê e não consulta quando a notificação já traz o estado', function () {
    ClientFactory::fake([]);

    $recebidos = PHPay::make('asaas', ['token' => 't'])
        ->inbound(asaasNotificacao(), ['asaas-access-token' => 'segredo'])
        ->withSecret('segredo')
        ->receive();

    expect($recebidos)->toHaveCount(1)
        ->and($recebidos[0])->toBeInstanceOf(Received::class)
        ->and($recebidos[0]->status())->toBe(PaymentStatus::PAID)
        ->and($recebidos[0]->payment)->toBeNull()
        ->and($recebidos[0]->event->key())->toBe('Asaas:evt_1')
        ->and(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('recusa a assinatura que não confere antes de ler qualquer coisa', function () {
    ClientFactory::fake([]);

    expect(fn () => PHPay::make('asaas', ['token' => 't'])
        ->inbound(asaasNotificacao(), ['asaas-access-token' => 'forjado'])
        ->withSecret('segredo')
        ->receive())
        ->toThrow(SignatureMismatchException::class, 'Asaas: a assinatura da notificação não confere');

    expect(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('a assinatura errada é uma ValidationException, para quem já trata o modelo de erros', function () {
    $erro = SignatureMismatchException::forGateway('Asaas');

    expect($erro)->toBeInstanceOf(ValidationException::class)
        ->and($erro->getCode())->toBe(401);
})->group('phpay');

it('em gateway que assina, exige o segredo', function () {
    expect(fn () => PHPay::make('asaas', ['token' => 't'])->inbound(asaasNotificacao())->receive())
        ->toThrow(ValidationException::class, 'withSecret()');
})->group('phpay');

it('em gateway que assina, não aceita trocar a assinatura por uma justificativa', function () {
    expect(fn () => PHPay::make('asaas', ['token' => 't'])
        ->inbound(asaasNotificacao(), ['asaas-access-token' => 'segredo'])
        ->trustedBecause('confio')
        ->receive())
        ->toThrow(ValidationException::class, 'Use withSecret() em vez de trustedBecause()');
})->group('phpay');

it('em gateway que não assina, recusa até alguém dizer por que confia na origem', function () {
    ClientFactory::fake([]);

    $corpo = (string) json_encode(['PaymentId' => 'a1b2', 'ChangeType' => 1]);

    expect(fn () => PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])->inbound($corpo)->receive())
        ->toThrow(ValidationException::class, 'trustedBecause()')
        ->and(fn () => PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])->inbound($corpo)->trustedBecause('   ')->receive())
        ->toThrow(ValidationException::class, 'trustedBecause()')
        ->and(fn () => PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])->inbound($corpo)->withSecret('s')->receive())
        ->toThrow(ValidationException::class, 'não há segredo para conferir');

    expect(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('consulta a cielo quando a notificação não traz estado, e o estado vem da consulta', function () {
    ClientFactory::fake(inboundJson([
        'Payment' => ['PaymentId' => 'a1b2', 'Type' => 'Pix', 'Amount' => 14990, 'Status' => 2],
    ]));

    $recebidos = PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])
        ->inbound((string) json_encode(['PaymentId' => 'a1b2', 'ChangeType' => 1]))
        ->trustedBecause('IP da Cielo na allowlist')
        ->receive();

    expect($recebidos[0]->event->requiresLookup())->toBeTrue()
        ->and($recebidos[0]->payment?->id)->toBe('a1b2')
        ->and($recebidos[0]->status())->toBe(PaymentStatus::PAID)
        ->and($recebidos[0]->isResolved())->toBeTrue()
        ->and((string) ClientFactory::recorded()[0]['request']->getUri())->toContain('apiquery')->toEndWith('1/sales/a1b2');
})->group('phpay');

it('não consulta a recorrência da cielo como se fosse venda', function () {
    ClientFactory::fake([]);

    $recebidos = PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])
        ->inbound((string) json_encode(['RecurrentPaymentId' => 'rec-1', 'ChangeType' => 4]))
        ->trustedBecause('IP da Cielo na allowlist')
        ->receive();

    expect($recebidos[0]->payment)->toBeNull()
        ->and($recebidos[0]->status())->toBeNull()
        ->and($recebidos[0]->isResolved())->toBeFalse()
        ->and(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('verifica o mercado pago com o data.id da query e consulta o pagamento', function () {
    ClientFactory::fake(inboundJson(['id' => 123, 'status' => 'approved', 'transaction_amount' => 10, 'payment_method_id' => 'pix']));

    $ts       = '1700000000';
    $manifest = 'id:123;request-id:req-1;ts:' . $ts . ';';
    $headers  = ['x-signature' => 'ts=' . $ts . ',v1=' . hash_hmac('sha256', $manifest, 'segredo'), 'x-request-id' => 'req-1'];
    $corpo    = (string) json_encode(['id' => 999, 'type' => 'payment', 'action' => 'payment.updated', 'data' => ['id' => '123']]);

    $recebidos = PHPay::make('mercadopago', ['accessToken' => 'TEST-1'])
        ->inbound($corpo, $headers)
        ->withSecret('segredo')
        ->withQuery(['data_id' => '123', 'type' => 'payment'])
        ->receive();

    expect($recebidos[0]->status())->toBe(PaymentStatus::PAID)
        ->and((string) ClientFactory::recorded()[0]['request']->getUri())->toEndWith('v1/payments/123');
})->group('phpay');

it('no mercado pago, sem a query, assina sobre o data.id do corpo', function () {
    ClientFactory::fake(inboundJson(['id' => 123, 'status' => 'pending']));

    $ts      = '1700000000';
    $headers = ['x-signature' => 'ts=' . $ts . ',v1=' . hash_hmac('sha256', 'id:123;ts:' . $ts . ';', 'segredo')];
    $corpo   = (string) json_encode(['id' => 999, 'type' => 'payment', 'action' => 'payment.created', 'data' => ['id' => 123]]);

    $recebidos = PHPay::make('mercadopago', ['accessToken' => 'TEST-1'])->inbound($corpo, $headers)->withSecret('segredo')->receive();

    expect($recebidos[0]->status())->toBe(PaymentStatus::PENDING);
})->group('phpay');

it('não consulta como pagamento o que o mercado pago notifica de outro tópico', function () {
    ClientFactory::fake([]);

    $ts      = '1700000000';
    $headers = ['x-signature' => 'ts=' . $ts . ',v1=' . hash_hmac('sha256', 'id:777;ts:' . $ts . ';', 'segredo')];
    $corpo   = (string) json_encode(['id' => 1, 'type' => 'topic_merchant_order_wh', 'action' => 'merchant_order.updated', 'data' => ['id' => '777']]);

    $recebidos = PHPay::make('mercadopago', ['accessToken' => 'TEST-1'])->inbound($corpo, $headers)->withSecret('segredo')->receive();

    expect($recebidos[0]->payment)->toBeNull()
        ->and($recebidos[0]->isResolved())->toBeFalse()
        ->and(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('marca como duplicada a notificação já vista, e não a consulta de novo', function () {
    ClientFactory::fake([]);

    $ts      = '1700000000';
    $headers = ['x-signature' => 'ts=' . $ts . ',v1=' . hash_hmac('sha256', 'id:123;ts:' . $ts . ';', 'segredo')];
    $corpo   = (string) json_encode(['id' => 999, 'type' => 'payment', 'action' => 'payment.updated', 'data' => ['id' => '123']]);

    $recebidos = PHPay::make('mercadopago', ['accessToken' => 'TEST-1'])
        ->inbound($corpo, $headers)
        ->withSecret('segredo')
        ->dedupeWith(memoria(['Mercado Pago:999']))
        ->receive();

    expect($recebidos[0]->duplicate)->toBeTrue()
        ->and($recebidos[0]->payment)->toBeNull()
        ->and(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('handle() entrega só o que é novo, e lembra depois que o handler terminou', function () {
    $memoria = memoria(['Asaas:evt_velho']);
    $vistos  = [];

    $entrada = fn (string $id) => PHPay::make('asaas', ['token' => 't'])
        ->inbound(asaasNotificacao($id), ['asaas-access-token' => 'segredo'])
        ->withSecret('segredo')
        ->dedupeWith($memoria);

    $entrada('evt_velho')->handle(function (Received $r) use (&$vistos) {
        $vistos[] = $r->event->id;
    });
    $entrada('evt_novo')->handle(function (Received $r) use (&$vistos) {
        $vistos[] = $r->event->id;
    });

    expect($vistos)->toBe(['evt_novo'])
        ->and($memoria->has('Asaas:evt_novo'))->toBeTrue();
})->group('phpay');

it('handle() não lembra o que o handler não conseguiu processar, para o reenvio passar', function () {
    $memoria = memoria();

    $entrada = PHPay::make('asaas', ['token' => 't'])
        ->inbound(asaasNotificacao('evt_1'), ['asaas-access-token' => 'segredo'])
        ->withSecret('segredo')
        ->dedupeWith($memoria);

    expect(fn () => $entrada->handle(function () {
        throw new RuntimeException('banco fora');
    }))->toThrow(RuntimeException::class, 'banco fora');

    expect($memoria->has('Asaas:evt_1'))->toBeFalse();
})->group('phpay');

it('sem id de notificação, nada é marcado como duplicado', function () {
    ClientFactory::fake([]);

    $recebidos = PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])
        ->inbound((string) json_encode(['RecurrentPaymentId' => 'r1', 'ChangeType' => 4]))
        ->trustedBecause('allowlist')
        ->dedupeWith(memoria(['Cielo:']))
        ->receive();

    expect($recebidos[0]->event->key())->toBeNull()
        ->and($recebidos[0]->duplicate)->toBeFalse();
})->group('phpay');

it('recusa a entrada e a consulta do evento onde a leitura de webhook não existe', function () {
    expect(fn () => PHPay::make('rede', ['affiliation' => 'pv', 'secret' => 's'])->inbound('{}'))
        ->toThrow(NotImplementedException::class, 'leitura de webhook')
        ->and(fn () => PHPay::make('abacatepay', ['token' => 't'])->lookupEvent(
            new Event('AbacatePay', EventType::UPDATED)
        ))
        ->toThrow(NotImplementedException::class, 'consulta do evento');
})->group('phpay');

it('a consulta do evento é declarada onde a leitura de webhook é', function (string $gateway) {
    $nome   = Gateway::from($gateway);
    $config = array_fill_keys($nome->credentials(), 'TEST-x');

    $declarado = Capability::EVENT_LOOKUP->supportedBy($nome->make($config));
    $lido      = Capability::WEBHOOK_EVENTS->supportedBy($nome->make($config));

    expect($declarado)->toBe($lido);
})->with(array_map(fn ($g) => $g->value, Gateway::cases()))->group('phpay');
