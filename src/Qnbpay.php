<?php

namespace CashierQnbpay;

use CashierCore\Cashier;
use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Typed access to the QNBpay driver and its extras:
 *
 *     Qnbpay::gateway()->installmentOptions(Money::of(10000, 'TRY'), '450803');
 *     Qnbpay::gateway('storeB')->client()->is3d();
 */
final class Qnbpay
{
    /**
     * @param  string|null  $connection  a connection from config('cashier-qnbpay.connections')
     */
    public static function gateway(?string $connection = null): QnbpayGateway
    {
        $gateway = Cashier::gateway('qnbpay'.($connection !== null ? ":{$connection}" : ''));

        return $gateway instanceof QnbpayGateway
            ? $gateway
            : throw GatewayMisconfigured::invalid('qnbpay', 'the registered "qnbpay" driver is not '.QnbpayGateway::class.'.');
    }
}
