<?php

use PHPay\Exceptions\ApiException;
use PHPay\Inter\InterGateway;
use PHPay\PHPay;
use PHPay\Support\{ChargeIntent, Method, Money, PaymentStatus};

function interComChave(array $responses, array &$history = []): InterGateway
{
    return new InterGateway(
        'client-id',
        'client-secret',
        true,
        client: interClient([interToken(), ...$responses], $history),
        pixKey: 'chave@exemplo.com',
    );
}

it('lê o copia e cola do inter na própria cobrança, e a expiração em segundos', function () {
    $phpay = PHPay::gateway(interComChave([jsonResponse([
        'txid'          => 'abc123abc123abc123abc123abc1',
        'status'        => 'ATIVA',
        'valor'         => ['original' => '149.90'],
        'pixCopiaECola' => '000201INTER',
        'calendario'    => ['criacao' => '2027-01-10T10:00:00Z', 'expiracao' => 3600],
    ], 201)]));

    $pagamento = $phpay->createPayment(ChargeIntent::pix(Money::reais('149,90')));

    expect($pagamento->gateway)->toBe('Inter')
        ->and($pagamento->id)->toBe('abc123abc123abc123abc123abc1')
        ->and($pagamento->method)->toBe(Method::PIX)
        ->and($pagamento->status)->toBe(PaymentStatus::PENDING)
        ->and($pagamento->pixCopyPaste)->toBe('000201INTER')
        ->and($pagamento->expiresAt?->format('Y-m-d H:i'))->toBe('2027-01-10 11:00');
})->group('inter');

it('lê o vencimento da cobrança com vencimento, que não tem expiração', function () {
    $history = [];
    $phpay   = PHPay::gateway(interComChave([jsonResponse([
        'txid'       => 'due123due123due123due123due1',
        'status'     => 'CONCLUIDA',
        'valor'      => ['original' => '149.90'],
        'calendario' => ['criacao' => '2027-01-01T10:00:00Z', 'dataDeVencimento' => '2027-01-10'],
    ])], $history));

    $pagamento = $phpay->findPayment('due123due123due123due123due1');

    expect($pagamento->status)->toBe(PaymentStatus::PAID)
        ->and($pagamento->amount?->toCentavos())->toBe(14990)
        ->and($pagamento->expiresAt?->format('Y-m-d'))->toBe('2027-01-10');
})->group('inter');

it('procura em cobv quando cob recusa o txid, porque o id não diz de qual é', function (int $recusa) {
    $history = [];
    $phpay   = PHPay::gateway(interComChave([
        jsonResponse(['title' => 'Cobrança não encontrada'], $recusa),
        jsonResponse(['txid' => 'due1', 'status' => 'ATIVA', 'calendario' => ['dataDeVencimento' => '2027-01-10']]),
    ], $history));

    $pagamento = $phpay->findPayment('due1');

    $uris = array_map(static fn (array $t): string => (string) $t['request']->getUri(), array_slice($history, 1));

    expect($uris[0])->toEndWith('/cob/due1')
        ->and($uris[1])->toEndWith('/cobv/due1')
        ->and($pagamento->id)->toBe('due1');
})->with([400, 404])->group('inter');

it('não procura em cobv quando o erro de cob não é sobre o txid', function () {
    $history = [];
    $phpay   = PHPay::gateway(interComChave([jsonResponse(['title' => 'escopo'], 403)], $history));

    expect(fn () => $phpay->findPayment('x1'))->toThrow(ApiException::class)
        ->and($history)->toHaveCount(2);
})->group('inter');

it('lança a recusa de cob quando nenhum dos dois acha', function () {
    $phpay = PHPay::gateway(interComChave([
        jsonResponse(['title' => 'imediata não encontrada'], 404),
        jsonResponse(['title' => 'com vencimento não encontrada'], 404),
    ]));

    expect(fn () => $phpay->findPayment('x1'))->toThrow(ApiException::class, 'GET pix/v2/cob/x1');
})->group('inter');
