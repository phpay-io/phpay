<?php

use PHPay\PHPay;
use PHPay\Support\{ChargeIntent, Method, Money, PaymentStatus};
use PHPay\Woovi\WooviGateway;

it('usa o correlationID como id, que é o que a consulta e o webhook usam', function () {
    $history = [];
    $phpay   = PHPay::gateway(new WooviGateway('app-id', true, wooviClient([
        jsonResponse(['charge' => [
            'correlationID'  => 'pedido-42',
            'status'         => 'ACTIVE',
            'value'          => 14990,
            'brCode'         => '000201WOOVI',
            'paymentLinkUrl' => 'https://woovi.com/pay/x',
            'expiresDate'    => '2027-01-10T23:59:59.000Z',
            'qrCodeImage'    => 'https://api.woovi.com/openpix/charge/brcode/image/x.png',
        ]]),
        jsonResponse(['charge' => ['correlationID' => 'pedido-42', 'status' => 'COMPLETED', 'value' => 14990]]),
    ], $history)));

    $criado = $phpay->createPayment(ChargeIntent::pix(Money::reais('149,90'), reference: 'pedido-42'));
    $achado = $phpay->findPayment($criado->id);

    expect($criado->id)->toBe('pedido-42')
        ->and($criado->method)->toBe(Method::PIX)
        ->and($criado->status)->toBe(PaymentStatus::PENDING)
        ->and($criado->pixCopyPaste)->toBe('000201WOOVI')
        ->and($criado->checkoutUrl)->toBe('https://woovi.com/pay/x')
        ->and($criado->get('charge.qrCodeImage'))->toEndWith('.png')
        ->and((string) $history[1]['request']->getUri())->toEndWith('/api/v1/charge/pedido-42')
        ->and($achado->status)->toBe(PaymentStatus::PAID)
        ->and($achado->amount?->toCentavos())->toBe(14990);
})->group('woovi');
