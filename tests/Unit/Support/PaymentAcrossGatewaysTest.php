<?php

use GuzzleHttp\Psr7\Response;
use PHPay\Contracts\{Capability, SupportsChargeIntents, SupportsCharges};
use PHPay\Exceptions\{NotImplementedException, ValidationException};
use PHPay\Http\ClientFactory;
use PHPay\PHPay;
use PHPay\Support\{Card, ChargeIntent, Customer, FallbackGateway, Gateway, Method, Money, Payment, PaymentResponse, PaymentStatus};

/*
| A volta do ChargeIntent. O mesmo copia e cola mora em seis caminhos
| diferentes entre os gateways, e quem troca de gateway não deveria reescrever
| a leitura. Aqui cada gateway responde no formato dele — conferido na
| documentação de cada um — e sai o mesmo Payment.
*/

afterEach(function () {
    ClientFactory::stopFaking();
});

function maria(): Customer
{
    return Customer::make(name: 'Maria Oliveira', document: '123.456.789-09', email: 'maria@exemplo.com');
}

function respostas(array ...$corpos): array
{
    return array_map(static fn (array $corpo): Response => new Response(200, [], (string) json_encode($corpo)), $corpos);
}

it('lê o copia e cola do pagar.me na última transação da cobrança', function () {
    ClientFactory::fake(respostas([
        'id'      => 'or_1',
        'status'  => 'pending',
        'amount'  => 14990,
        'charges' => [[
            'id'               => 'ch_1',
            'status'           => 'pending',
            'payment_method'   => 'pix',
            'last_transaction' => ['qr_code' => '000201PAGARME', 'qr_code_url' => 'https://img', 'expires_at' => '2027-01-10T23:59:59Z'],
        ]],
    ]));

    $pagamento = PHPay::make('pagarme', ['secretKey' => 'sk_test_1'])
        ->createPayment(ChargeIntent::pix(Money::reais('149,90'), maria()));

    expect($pagamento->gateway)->toBe('Pagar.me')
        ->and($pagamento->id)->toBe('or_1')
        ->and($pagamento->method)->toBe(Method::PIX)
        ->and($pagamento->status)->toBe(PaymentStatus::PENDING)
        ->and($pagamento->pixCopyPaste)->toBe('000201PAGARME')
        ->and($pagamento->expiresAt?->format('Y-m-d'))->toBe('2027-01-10')
        ->and($pagamento->amount?->toCentavos())->toBe(14990);
})->group('support');

it('lê a linha digitável do pagar.me em line, porque barcode é a URL de uma imagem', function () {
    ClientFactory::fake(respostas([
        'id'      => 'or_2',
        'charges' => [[
            'status'           => 'pending',
            'payment_method'   => 'boleto',
            'last_transaction' => [
                'line'    => '34191.09008 00000.000000 00000.000000 1 00000000010000',
                'barcode' => 'https://api.pagar.me/core/v5/transactions/tran_1/barcode',
                'pdf'     => 'https://api.pagar.me/core/v5/transactions/tran_1/pdf',
                'due_at'  => '2027-01-10T00:00:00Z',
            ],
        ]],
    ]));

    $pagamento = PHPay::make('pagarme', ['secretKey' => 'sk_test_1'])->findPayment('or_2');

    expect($pagamento->boletoLine)->toBe('34191.09008 00000.000000 00000.000000 1 00000000010000')
        ->and($pagamento->boletoUrl)->toEndWith('/pdf')
        ->and($pagamento->method)->toBe(Method::BOLETO)
        ->and(ClientFactory::recorded()[0]['request']->getMethod())->toBe('GET')
        ->and((string) ClientFactory::recorded()[0]['request']->getUri())->toEndWith('/orders/or_2');
})->group('support');

it('deixa nulo o status de um pix recém-criado no pagbank, que ainda não tem cobrança', function () {
    /*
     * o pedido do PagBank não tem estado próprio, e o Pix volta com
     * charges: [] até ser pago. Ler "pendente" ali seria inferir um estado que
     * o gateway não mandou.
     */
    ClientFactory::fake(respostas([
        'id'       => 'ORDE_1',
        'qr_codes' => [['id' => 'QRCO_1', 'text' => '000201PAGBANK', 'amount' => ['value' => 14990], 'expiration_date' => '2027-01-10T23:59:59-03:00']],
        'charges'  => [],
    ]));

    $pagamento = PHPay::make('pagbank', ['token' => 't'])
        ->createPayment(ChargeIntent::pix(Money::reais('149,90'), maria()));

    expect($pagamento->id)->toBe('ORDE_1')
        ->and($pagamento->method)->toBe(Method::PIX)
        ->and($pagamento->status)->toBeNull()
        ->and($pagamento->pixCopyPaste)->toBe('000201PAGBANK')
        ->and($pagamento->expiresAt?->format('c'))->toBe('2027-01-10T23:59:59-03:00');
})->group('support');

it('acha o PDF do boleto do pagbank pelo media, porque os três links são SELF', function () {
    ClientFactory::fake(respostas([
        'id'      => 'ORDE_2',
        'charges' => [[
            'status'         => 'WAITING',
            'amount'         => ['value' => 10000],
            'payment_method' => ['type' => 'BOLETO', 'boleto' => ['formatted_barcode' => '03399.00000 00000.000000 00000.000000 1 00000000010000', 'due_date' => '2027-01-10']],
            'links'          => [
                ['rel' => 'SELF', 'href' => 'https://boleto/png', 'media' => 'image/png'],
                ['rel' => 'SELF', 'href' => 'https://boleto/pdf', 'media' => 'application/pdf'],
            ],
        ]],
    ]));

    $pagamento = PHPay::make('pagbank', ['token' => 't'])->findPayment('ORDE_2');

    expect($pagamento->status)->toBe(PaymentStatus::PENDING)
        ->and($pagamento->method)->toBe(Method::BOLETO)
        ->and($pagamento->boletoUrl)->toBe('https://boleto/pdf')
        ->and($pagamento->amount?->toCentavos())->toBe(10000);
})->group('support');

it('lê o copia e cola do mercado pago já na criação, e o valor como número ou texto', function (int|float|string $valor) {
    ClientFactory::fake(respostas([
        'id'                   => 123456789,
        'status'               => 'pending',
        'payment_method_id'    => 'pix',
        'payment_type_id'      => 'bank_transfer',
        'transaction_amount'   => $valor,
        'date_of_expiration'   => '2027-01-10T23:59:59.000-04:00',
        'point_of_interaction' => ['transaction_data' => ['qr_code' => '000201MP', 'ticket_url' => 'https://mp/ticket']],
    ]));

    $pagamento = PHPay::make('mercadopago', ['accessToken' => 'TEST-1'])->findPayment('123456789');

    /* uma requisição só: o código vem na própria cobrança */
    expect(ClientFactory::recorded())->toHaveCount(1)
        ->and($pagamento->id)->toBe('123456789')
        ->and($pagamento->method)->toBe(Method::PIX)
        ->and($pagamento->pixCopyPaste)->toBe('000201MP')
        ->and($pagamento->checkoutUrl)->toBe('https://mp/ticket')
        ->and($pagamento->amount?->toCentavos())->toBe(2450);
})->with([24.5, '24.50'])->group('support');

it('lê o pix da cielo debaixo de Payment, com o status em inteiro', function () {
    ClientFactory::fake(respostas([
        'MerchantOrderId' => 'pedido-1',
        'Payment'         => ['PaymentId' => 'a1b2', 'Type' => 'Pix', 'Amount' => 14990, 'Status' => 12, 'QrCodeString' => '000201CIELO'],
    ]));

    $pagamento = PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])
        ->createPayment(ChargeIntent::pix(Money::reais('149,90'), maria()));

    expect($pagamento->id)->toBe('a1b2')
        ->and($pagamento->method)->toBe(Method::PIX)
        ->and($pagamento->status)->toBe(PaymentStatus::PENDING)
        ->and($pagamento->pixCopyPaste)->toBe('000201CIELO');
})->group('support');

it('lê o crédito autorizado da cielo como autorizado, não como pago', function () {
    ClientFactory::fake(respostas([
        'Payment' => ['PaymentId' => 'c3d4', 'Type' => 'CreditCard', 'Amount' => 14990, 'Status' => 1],
    ]));

    $pagamento = PHPay::make('cielo', ['merchantId' => 'i', 'merchantKey' => 'k'])->findPayment('c3d4');

    expect($pagamento->status)->toBe(PaymentStatus::AUTHORIZED)
        ->and($pagamento->method)->toBe(Method::CREDIT_CARD)
        ->and((string) ClientFactory::recorded()[0]['request']->getUri())->toContain('apiquery');
})->group('support');

it('lê o boleto da efí plano na criação e aninhado na consulta', function () {
    ClientFactory::fake([
        new Response(200, [], '{"access_token":"t","token_type":"Bearer","expires_in":3600}'),
        ...respostas(
            ['data' => [
                'charge_id' => 42, 'status' => 'waiting', 'total' => 14990, 'payment' => 'banking_billet',
                'barcode'   => '00000.00000 00000.000000 00000.000000 0 00000000014990',
                'pix'       => ['qrcode' => '000201EFI'], 'pdf' => ['charge' => 'https://efi/pdf'], 'expire_at' => '2027-01-10',
            ]],
            ['data' => [
                'charge_id' => 42, 'status' => 'paid', 'total' => 14990,
                'payment'   => ['method' => 'banking_billet', 'banking_billet' => [
                    'barcode' => '00000.00000 00000.000000 00000.000000 0 00000000014990',
                    'pdf'     => ['charge' => 'https://efi/pdf'], 'expire_at' => '2027-01-10',
                ]],
            ]],
        ),
    ]);

    $efi    = PHPay::make('efi', ['clientId' => 'i', 'clientSecret' => 's']);
    $criado = $efi->createPayment(ChargeIntent::boleto(Money::reais('149,90'), maria(), '2027-01-10', 'Plano'));
    $achado = $efi->findPayment('42');

    foreach ([$criado, $achado] as $pagamento) {
        expect($pagamento->id)->toBe('42')
            ->and($pagamento->method)->toBe(Method::BOLETO)
            ->and($pagamento->boletoLine)->toBe('00000.00000 00000.000000 00000.000000 0 00000000014990')
            ->and($pagamento->boletoUrl)->toBe('https://efi/pdf')
            ->and($pagamento->expiresAt?->format('Y-m-d'))->toBe('2027-01-10');
    }

    expect($criado->pixCopyPaste)->toBe('000201EFI')
        ->and($criado->status)->toBe(PaymentStatus::PENDING)
        ->and($achado->status)->toBe(PaymentStatus::PAID)
        ->and($achado->amount?->toCentavos())->toBe(14990);
})->group('support');

it('devolve o link de checkout da abacatepay, que não tem copia e cola', function () {
    ClientFactory::fake(respostas([
        'data'  => ['id' => 'bill_1', 'url' => 'https://abacatepay.com/pay/bill_1', 'status' => 'PENDING', 'methods' => ['PIX'], 'devMode' => true],
        'error' => null,
    ]));

    $pagamento = PHPay::make('abacatepay', ['token' => 't'])->createPayment(
        ChargeIntent::pix(Money::reais('149,90'), Customer::make(name: 'Maria Oliveira', document: '123.456.789-09', email: 'maria@exemplo.com', phone: '(11) 99999-0000'))
            ->withExtra(['returnUrl' => 'https://loja/voltar', 'completionUrl' => 'https://loja/pronto'])
    );

    expect($pagamento->id)->toBe('bill_1')
        ->and($pagamento->checkoutUrl)->toBe('https://abacatepay.com/pay/bill_1')
        ->and($pagamento->pixCopyPaste)->toBeNull()
        ->and($pagamento->method)->toBe(Method::PIX)
        ->and($pagamento->status)->toBe(PaymentStatus::PENDING)
        ->and($pagamento->amount?->toCentavos())->toBe(14990);
})->group('support');

it('lê a aprovação da rede como autorização quando a captura foi desligada', function (?bool $captura, PaymentStatus $esperado) {
    ClientFactory::fake([
        new Response(200, [], '{"access_token":"t","expires_in":3600}'),
        new Response(200, [], '{"tid":"9","returnCode":"00","returnMessage":"Success."}'),
    ]);

    $intent = ChargeIntent::credito(
        Money::reais('149,90'),
        maria(),
        Card::make('4111 1111 1111 1111', 'MARIA OLIVEIRA', '07', '2030', '123'),
    );

    $pagamento = PHPay::make('rede', ['affiliation' => 'pv', 'secret' => 's'])
        ->createPayment($captura === null ? $intent : $intent->withExtra(['capture' => $captura]));

    expect($pagamento->id)->toBe('9')
        ->and($pagamento->method)->toBe(Method::CREDIT_CARD)
        ->and($pagamento->status)->toBe($esperado);
})->with([
    'sem dizer'         => [null, PaymentStatus::PAID],
    'captura ligada'    => [true, PaymentStatus::PAID],
    'captura desligada' => [false, PaymentStatus::AUTHORIZED],
])->group('support');

it('não declara consulta onde o formato não está confirmado ou não existe', function (string $gateway, array $config) {
    $phpay = PHPay::make($gateway, $config);

    expect($phpay->supports(Capability::PAYMENTS))->toBeTrue()
        ->and($phpay->supports(Capability::PAYMENT_LOOKUP))->toBeFalse()
        ->and(fn () => $phpay->findPayment('x'))->toThrow(NotImplementedException::class);
})->with([
    'abacatepay, que não consulta por id na v1'   => ['abacatepay', ['token' => 't']],
    'rede, cuja consulta na v2 não foi conferida' => ['rede', ['affiliation' => 'pv', 'secret' => 's']],
])->group('support');

it('declara a resposta portável nos dez', function (Gateway $gateway) {
    $config = array_fill_keys($gateway->credentials(), 'TEST-x');

    expect(Capability::PAYMENTS->supportedBy($gateway->make($config)))->toBeTrue();
})->with(Gateway::cases())->group('support');

it('diz no fallback qual gateway cobrou, o que o array do createCharge() não diz', function () {
    $tentativas = [];

    ClientFactory::fake([
        new Response(401, [], '{"error":"credencial"}'),
        ...respostas(['id' => 1, 'status' => 'pending', 'payment_method_id' => 'pix', 'point_of_interaction' => ['transaction_data' => ['qr_code' => '000201MP']]]),
    ]);

    $pagamento = PHPay::gateway(new FallbackGateway([
        Gateway::WOOVI->make(['appId' => 'a']),
        Gateway::MERCADO_PAGO->make(['accessToken' => 'TEST-1']),
    ], function (string $gateway) use (&$tentativas): void {
        $tentativas[] = $gateway;
    }))->createPayment(ChargeIntent::pix(Money::reais('149,90'), maria()));

    expect($pagamento->gateway)->toBe('Mercado Pago')
        ->and($pagamento->pixCopyPaste)->toBe('000201MP')
        ->and($tentativas)->toBe(['Woovi', 'Mercado Pago']);
})->group('support');

it('recusa a resposta portável no fallback sem nenhum gateway que a dê', function () {
    $antigo = new class () implements SupportsChargeIntents {
        public function name(): string
        {
            return 'Antigo';
        }

        public function charge(): object
        {
            return new stdClass();
        }

        public function supportedMethods(): array
        {
            return [Method::PIX];
        }

        public function createCharge(ChargeIntent $intent): array
        {
            return ['id' => 'x'];
        }
    };

    $fallback = new FallbackGateway([$antigo]);

    expect($fallback->createCharge(ChargeIntent::pix(Money::reais(10))))->toBe(['id' => 'x'])
        ->and(fn () => $fallback->createPayment(ChargeIntent::pix(Money::reais(10))))
        ->toThrow(ValidationException::class, 'SupportsPayments');
})->group('support');

it('recusa pela facade quem não declara, antes de qualquer HTTP', function () {
    $minimo = new class () implements SupportsCharges {
        public function name(): string
        {
            return 'Minimo';
        }

        public function charge(): object
        {
            return new stdClass();
        }
    };

    expect(fn () => PHPay::gateway($minimo)->createPayment(ChargeIntent::pix(Money::reais(10))))
        ->toThrow(NotImplementedException::class, 'Minimo não suporta resposta portável.')
        ->and(fn () => PHPay::gateway($minimo)->findPayment('x'))
        ->toThrow(NotImplementedException::class, 'Minimo não suporta consulta de cobrança.');
})->group('support');

it('descarta o campo que não lê em vez de lançar, porque a cobrança já existe', function () {
    $corpo = ['negativo' => -1, 'tresCasas' => '10.123', 'data' => 'não é data', 'id' => 7, 'vazio' => ''];

    expect(PaymentResponse::centavos($corpo, 'negativo'))->toBeNull()
        ->and(PaymentResponse::reais($corpo, 'tresCasas'))->toBeNull()
        ->and(PaymentResponse::date($corpo, 'data'))->toBeNull()
        ->and(PaymentResponse::id($corpo, 'id'))->toBe('7')
        ->and(PaymentResponse::string($corpo, 'vazio'))->toBeNull()
        ->and(PaymentResponse::string($corpo, 'nao.existe'))->toBeNull();
})->group('support');

it('carrega o corpo cru e o lê por caminho', function () {
    $pagamento = new Payment(gateway: 'X', id: '1', payload: ['a' => ['b' => [['c' => 'd']]]]);

    expect($pagamento->get('a.b.0.c'))->toBe('d')
        ->and($pagamento->get('a.x', 'padrão'))->toBe('padrão')
        ->and($pagamento->isComplete())->toBeTrue()
        ->and((new Payment(gateway: 'X', id: '1', missing: ['pixCopyPaste']))->isComplete())->toBeFalse();
})->group('support');
