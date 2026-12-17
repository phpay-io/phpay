<?php

namespace PHPay\Webhooks;

/**
 * the notifications already handled, kept by whoever integrates.
 *
 * gateways resend a notification until they get a 2xx, so the same one
 * arrives twice and, handled twice, releases the order twice. Telling the
 * second one apart needs memory between requests, and the library has none on
 * purpose — so the memory is yours, behind these two methods. A table with a
 * unique key, Redis `SET NX` or a framework cache all fit.
 *
 * no `psr/simple-cache` here: two methods do not justify a dependency in a
 * payments library.
 */
interface SeenEvents
{
    /**
     * whether this notification was already handled.
     *
     * @param string $key `Event::key()`, unique across gateways
     * @return bool
     */
    public function has(string $key): bool;

    /**
     * mark this notification as handled.
     *
     * called by `Inbound::handle()` only **after** the handler returned, so a
     * handler that fails leaves the notification unseen and the gateway's
     * resend is processed.
     *
     * @param string $key `Event::key()`
     * @return void
     */
    public function remember(string $key): void;
}
