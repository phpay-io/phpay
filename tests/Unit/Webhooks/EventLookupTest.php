<?php

use GuzzleHttp\Psr7\Response;
use PHPay\Exceptions\ValidationException;
use PHPay\Http\ClientFactory;
use PHPay\Inter\InterGateway;
use PHPay\PHPay;
use PHPay\Support\PaymentStatus;

/*
| "Consultar" não é findPayment($evento->resourceId). Cada teste aqui prende
| QUAL endpoint a consulta bate, porque o erro que importa não levanta: ele
| consulta o id errado e devolve a cobrança errada, ou nenhuma, calado.
*/

afterEach(function () {
    ClientFactory::stopFaking();
});

function lookupJson(array ...$corpos): array
{
    return array_map(static fn (array $corpo): Response => new Response(200, [], (string) json_encode($corpo)), $corpos);
}

function lookupUri(int $index = 0): string
{
    return (string) ClientFactory::recorded()[$index]['request']->getUri();
}

it('no pagbank, consulta pelo pedido do corpo, não pela cobrança do evento', function () {
    ClientFactory::fake(lookupJson(['id' => 'ORDE_1', 'charges' => [['id' => 'CHAR_1', 'status' => 'PAID']]]));

    $phpay  = PHPay::make('pagbank', ['token' => 't']);
    $evento = $phpay->webhookEvents(['id' => 'ORDE_1', 'charges' => [['id' => 'CHAR_1', 'status' => 'PAID']]])[0];

    expect($evento->resourceId)->toBe('CHAR_1')
        ->and($phpay->lookupEvent($evento)?->status)->toBe(PaymentStatus::PAID)
        ->and(lookupUri())->toEndWith('orders/ORDE_1');
})->group('phpay');

it('no pagar.me, consulta o pedido: o próprio em order.*, o da cobrança em charge.*', function (array $corpo, string $pedido) {
    ClientFactory::fake(lookupJson(['id' => $pedido, 'charges' => [['status' => 'paid']]]));

    $phpay = PHPay::make('pagarme', ['secretKey' => 'sk_test_1']);

    $phpay->lookupEvent($phpay->webhookEvents($corpo)[0]);

    expect(lookupUri())->toEndWith("orders/{$pedido}");
})->with([
    'pedido'   => [['id' => 'hook_1', 'type' => 'order.paid', 'data' => ['id' => 'or_1']], 'or_1'],
    'cobrança' => [['id' => 'hook_2', 'type' => 'charge.paid', 'data' => ['id' => 'ch_1', 'order' => ['id' => 'or_2']]], 'or_2'],
])->group('phpay');

it('no pagar.me, não consulta como pedido o que não é pedido nem cobrança', function () {
    ClientFactory::fake([]);

    $phpay = PHPay::make('pagarme', ['secretKey' => 'sk_test_1']);

    expect($phpay->lookupEvent($phpay->webhookEvents(['type' => 'chargeback.received', 'data' => ['id' => 'chbk_1']])[0]))->toBeNull()
        ->and($phpay->lookupEvent($phpay->webhookEvents(['type' => 'charge.paid', 'data' => ['id' => 'ch_1']])[0]))->toBeNull()
        ->and(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('na woovi, consulta pelo correlationID, e o pix sem cobrança não tem o que consultar', function () {
    ClientFactory::fake(lookupJson(['charge' => ['correlationID' => 'pedido-1', 'status' => 'COMPLETED', 'value' => 100]]));

    $phpay = PHPay::make('woovi', ['appId' => 'a']);

    $pago   = $phpay->webhookEvents(['event' => 'OPENPIX:CHARGE_COMPLETED', 'charge' => ['correlationID' => 'pedido-1', 'status' => 'COMPLETED']])[0];
    $avulso = $phpay->webhookEvents(['event' => 'OPENPIX:TRANSACTION_RECEIVED', 'pix' => ['endToEndId' => 'E1']])[0];

    expect($phpay->lookupEvent($pago)?->status)->toBe(PaymentStatus::PAID)
        ->and(lookupUri())->toEndWith('api/v1/charge/pedido-1')
        ->and($phpay->lookupEvent($avulso))->toBeNull();
})->group('phpay');

it('no asaas, evento sem cobrança não consulta nada', function () {
    ClientFactory::fake([]);

    $phpay = PHPay::make('asaas', ['token' => 't']);

    expect($phpay->lookupEvent($phpay->webhookEvents(['id' => 'evt_9', 'event' => 'TRANSFER_DONE', 'transfer' => ['id' => 't1']])[0]))->toBeNull()
        ->and(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('no inter, consulta o txid do pix recebido, e nada para o pix sem cobrança ou a devolução', function () {
    $history = [];
    $gateway = new InterGateway('id', 'secret', true, client: interClient([
        interToken(),
        jsonResponse(['txid' => 'tx1', 'status' => 'CONCLUIDA', 'valor' => ['original' => '10.00']]),
    ], $history));

    $eventos = $gateway->webhookEvents([
        ['txid' => 'tx1', 'endToEndId' => 'E1', 'valor' => '10.00', 'horario' => '2027-01-10T10:00:00Z'],
        ['endToEndId' => 'E2', 'valor' => '5.00', 'horario' => '2027-01-10T10:00:00Z'],
        ['txid' => 'tx3', 'endToEndId' => 'E3', 'valor' => '1.00', 'devolucoes' => [['id' => 'd1', 'rtrId' => 'D1', 'status' => 'EM_PROCESSAMENTO']]],
    ]);

    $tipos = array_map(fn ($e) => [$e->resourceId, $e->type->name], $eventos);

    expect($gateway->lookupEvent($eventos[0])?->status)->toBe(PaymentStatus::PAID)
        ->and((string) $history[1]['request']->getUri())->toEndWith('pix/v2/cob/tx1')
        ->and($gateway->lookupEvent($eventos[1]))->toBeNull()
        ->and($tipos[3])->toBe(['d1', 'REFUNDED'])
        ->and($gateway->lookupEvent($eventos[3]))->toBeNull()
        ->and($history)->toHaveCount(2);
})->group('phpay');

it('na efí, troca o token pela cobrança da última mudança, e o token vem como formulário', function () {
    ClientFactory::fake([
        new Response(200, [], '{"access_token":"t","token_type":"Bearer","expires_in":3600}'),
        ...lookupJson(
            ['code' => 200, 'data' => [
                ['id' => 1, 'type' => 'charge', 'status' => ['current' => 'new', 'previous' => null], 'identifiers' => ['charge_id' => 100]],
                ['id' => 2, 'type' => 'charge', 'status' => ['current' => 'paid', 'previous' => 'waiting'], 'identifiers' => ['charge_id' => 101]],
            ]],
            ['code' => 200, 'data' => ['charge_id' => 101, 'status' => 'paid', 'total' => 1000]],
        ),
    ]);

    $phpay  = PHPay::make('efi', ['clientId' => 'i', 'clientSecret' => 's']);
    $evento = $phpay->webhookEvents('notification=tok-abc')[0];

    expect($evento->resourceId)->toBe('tok-abc')
        ->and($evento->requiresLookup())->toBeTrue()
        ->and($evento->key())->toBeNull()
        ->and($phpay->lookupEvent($evento)?->status)->toBe(PaymentStatus::PAID)
        ->and(lookupUri(1))->toEndWith('v1/notification/tok-abc')
        ->and(lookupUri(2))->toEndWith('v1/charge/101');
})->group('phpay');

it('na efí, o pix não é consultado como boleto', function () {
    ClientFactory::fake([]);

    $phpay  = PHPay::make('efi', ['clientId' => 'i', 'clientSecret' => 's']);
    $evento = $phpay->webhookEvents(['pix' => [['txid' => 'tx1', 'endToEndId' => 'E1', 'valor' => '1.00']]])[0];

    expect($phpay->lookupEvent($evento))->toBeNull()
        ->and(ClientFactory::recorded())->toBe([]);
})->group('phpay');

it('na efí, corpo que não é JSON nem o formulário da notificação continua recusado', function () {
    expect(fn () => PHPay::make('efi', ['clientId' => 'i', 'clientSecret' => 's'])->webhookEvents('qualquer=coisa'))
        ->toThrow(ValidationException::class);
})->group('phpay');

it('lê o id da notificação onde o gateway manda um', function (string $gateway, array $config, array $corpo, ?string $chave) {
    expect(PHPay::make($gateway, $config)->webhookEvents($corpo)[0]->key())->toBe($chave);
})->with([
    'asaas'        => ['asaas', ['token' => 't'], ['id' => 'evt_1', 'event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_1']], 'Asaas:evt_1'],
    'mercado pago' => ['mercadopago', ['accessToken' => 'TEST-1'], ['id' => 12345, 'type' => 'payment', 'data' => ['id' => '9']], 'Mercado Pago:12345'],
    'pagar.me'     => ['pagarme', ['secretKey' => 'sk_test_1'], ['id' => 'hook_1', 'type' => 'order.paid', 'data' => ['id' => 'or_1']], 'Pagar.me:hook_1'],
    'woovi'        => ['woovi', ['appId' => 'a'], ['event' => 'OPENPIX:CHARGE_COMPLETED', 'charge' => ['correlationID' => 'c1']], 'Woovi:c1:OPENPIX:CHARGE_COMPLETED'],
    'efí pix'      => ['efi', ['clientId' => 'i', 'clientSecret' => 's'], ['pix' => [['txid' => 'tx1', 'endToEndId' => 'E1']]], 'Efí:E1'],
    'pagbank'      => ['pagbank', ['token' => 't'], ['id' => 'ORDE_1', 'charges' => [['id' => 'CHAR_1', 'status' => 'PAID']]], null],
    'cielo'        => ['cielo', ['merchantId' => 'i', 'merchantKey' => 'k'], ['PaymentId' => 'p1', 'ChangeType' => 1], null],
])->group('phpay');

it('a devolução em processamento e a concluída são notificações diferentes, com o mesmo rtrId', function () {
    $gateway = new InterGateway('id', 'secret');

    $chaves = array_map(fn ($status) => $gateway->webhookEvents([[
        'txid'       => 'tx1',
        'endToEndId' => 'E1',
        'devolucoes' => [['id' => 'd1', 'rtrId' => 'D1', 'status' => $status]],
    ]])[1]->key(), ['EM_PROCESSAMENTO', 'DEVOLVIDO']);

    expect($chaves)->toBe(['Inter:D1:EM_PROCESSAMENTO', 'Inter:D1:DEVOLVIDO']);
})->group('phpay');
