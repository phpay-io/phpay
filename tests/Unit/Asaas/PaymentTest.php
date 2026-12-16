<?php

use PHPay\Asaas\AsaasGateway;
use PHPay\Exceptions\ApiException;
use PHPay\PHPay;
use PHPay\Support\{ChargeIntent, Customer, Method, Money, PaymentStatus};

function asaasPix(): ChargeIntent
{
    return ChargeIntent::pix(
        Money::reais('149,90'),
        Customer::make(name: 'Maria Oliveira', document: '123.456.789-09', id: 'cus_1'),
        dueDate: '2027-01-10',
    );
}

it('lê o copia e cola no endpoint próprio, depois de criar', function () {
    $history = [];
    $phpay   = PHPay::gateway(new AsaasGateway('token', true, mockClient([
        jsonResponse(['id' => 'pay_1', 'status' => 'PENDING', 'billingType' => 'PIX', 'value' => 149.9, 'invoiceUrl' => 'https://asaas/i/pay_1']),
        jsonResponse(['payload' => '000201PIX', 'encodedImage' => 'iVBOR', 'expirationDate' => '2027-01-10 23:59:59']),
    ], $history)));

    $pagamento = $phpay->createPayment(asaasPix());

    expect($history)->toHaveCount(2)
        ->and($history[0]['request']->getMethod())->toBe('POST')
        ->and((string) $history[1]['request']->getUri())->toEndWith('/payments/pay_1/pixQrCode')
        ->and($pagamento->gateway)->toBe('Asaas')
        ->and($pagamento->id)->toBe('pay_1')
        ->and($pagamento->method)->toBe(Method::PIX)
        ->and($pagamento->status)->toBe(PaymentStatus::PENDING)
        ->and($pagamento->amount?->equals(Money::reais('149,90')))->toBeTrue()
        ->and($pagamento->pixCopyPaste)->toBe('000201PIX')
        ->and($pagamento->checkoutUrl)->toBe('https://asaas/i/pay_1')
        ->and($pagamento->expiresAt?->format('Y-m-d'))->toBe('2027-01-10')
        ->and($pagamento->isComplete())->toBeTrue()
        ->and($pagamento->get('encodedImage'))->toBeNull();
})->group('asaas');

it('não lança quando a leitura depois da escrita falha, porque a cobrança já existe', function () {
    /*
     * o teste que a issue #196 exige. Se o GET do copia e cola falhar e a lib
     * lançar, quem chamou lê "falhou" e cria outra cobrança — a cobrança dupla
     * que o RetryPolicy existe para impedir, entrando por outra porta.
     */
    $history = [];
    $phpay   = PHPay::gateway(new AsaasGateway('token', true, mockClient([
        jsonResponse(['id' => 'pay_1', 'status' => 'PENDING', 'billingType' => 'PIX']),
        jsonResponse(['errors' => [['description' => 'indisponível']]], 500),
    ], $history)));

    $pagamento = $phpay->createPayment(asaasPix());

    expect($pagamento->id)->toBe('pay_1')
        ->and($pagamento->isComplete())->toBeFalse()
        ->and($pagamento->missing)->toBe(['pixCopyPaste'])
        ->and($pagamento->pixCopyPaste)->toBeNull()
        ->and($history)->toHaveCount(2);
})->group('asaas');

it('lança quando quem falha é a própria criação', function () {
    $phpay = PHPay::gateway(new AsaasGateway('token', true, mockClient([
        jsonResponse(['errors' => [['description' => 'valor inválido']]], 400),
    ])));

    expect(fn () => $phpay->createPayment(asaasPix()))->toThrow(ApiException::class, 'valor inválido');
})->group('asaas');

it('lê a linha digitável do boleto no endpoint próprio', function () {
    $history = [];
    $phpay   = PHPay::gateway(new AsaasGateway('token', true, mockClient([
        jsonResponse(['id' => 'pay_2', 'status' => 'PENDING', 'billingType' => 'BOLETO', 'bankSlipUrl' => 'https://asaas/b/pay_2.pdf', 'dueDate' => '2027-01-10']),
        jsonResponse(['identificationField' => '23793.38128 60000.000003 00000.000400 1 84340000010000']),
    ], $history)));

    $pagamento = $phpay->createPayment(ChargeIntent::boleto(
        Money::reais(100),
        Customer::make(name: 'Maria Oliveira', document: '123.456.789-09', id: 'cus_1'),
        '2027-01-10',
    ));

    expect((string) $history[1]['request']->getUri())->toEndWith('/payments/pay_2/identificationField')
        ->and($pagamento->method)->toBe(Method::BOLETO)
        ->and($pagamento->boletoLine)->toBe('23793.38128 60000.000003 00000.000400 1 84340000010000')
        ->and($pagamento->boletoUrl)->toBe('https://asaas/b/pay_2.pdf')
        ->and($pagamento->pixCopyPaste)->toBeNull();
})->group('asaas');

it('consulta sem ler o copia e cola de uma cobrança já paga', function () {
    $history = [];
    $phpay   = PHPay::gateway(new AsaasGateway('token', true, mockClient([
        jsonResponse(['id' => 'pay_1', 'status' => 'RECEIVED', 'billingType' => 'PIX', 'value' => 149.9]),
    ], $history)));

    $pagamento = $phpay->findPayment('pay_1');

    /* um código que ninguém mais pode pagar não vale uma requisição */
    expect($history)->toHaveCount(1)
        ->and((string) $history[0]['request']->getUri())->toEndWith('/payments/pay_1')
        ->and($pagamento->status)->toBe(PaymentStatus::PAID)
        ->and($pagamento->amount?->toCentavos())->toBe(14990)
        ->and($pagamento->isComplete())->toBeTrue();
})->group('asaas');

it('deixa o método nulo quando o pagador ainda vai escolher', function () {
    $phpay = PHPay::gateway(new AsaasGateway('token', true, mockClient([
        jsonResponse(['id' => 'pay_3', 'status' => 'PENDING', 'billingType' => 'UNDEFINED']),
    ])));

    expect($phpay->findPayment('pay_3')->method)->toBeNull();
})->group('asaas');
