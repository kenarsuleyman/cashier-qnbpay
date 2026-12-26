<?php

namespace CashierQnbpay\Support;

use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CustomerProfile;

/**
 * QNBpay's formats for customers and cards.
 */
final class CustomerFields
{
    /**
     * The card_customer_id cards are stored for: the gateway reference once the customer has a
     * card, else the local cashier_customers id. A card_id only resolves together with it.
     */
    public static function customerNumber(CustomerProfile $customer): string
    {
        return (string) ($customer->gatewayReference ?? $customer->customerId
            ?? throw new InvalidGatewayRequest('QNBpay needs a card customer id (the cashier customer id).'));
    }

    /**
     * The national number without "+90" (e.g. 5350000000).
     */
    public static function phone(CustomerProfile $customer): string
    {
        $digits = preg_replace('/\D/', '', (string) $customer->phone);

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    /**
     * The customer's IPv4 address. QNBpay refuses IPv6 ("Invalid IP format.", status 1) before
     * the bank sees the payment, so a customer who only has one is sent as an unknown address.
     */
    public static function ip(CustomerProfile $customer): string
    {
        // An IPv4 address may arrive written as IPv6: ::ffff:85.105.10.20.
        $ip = preg_replace('/^::ffff:(?=\d+\.)/i', '', (string) $customer->ip);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: '127.0.0.1';
    }

    public static function brand(string $number): ?string
    {
        return match (true) {
            str_starts_with($number, '4') => 'VISA',
            preg_match('/^(5[1-5]|2[2-7])/', $number) === 1 => 'MASTER_CARD',
            preg_match('/^(9792|65)/', $number) === 1 => 'TROY',
            preg_match('/^3[47]/', $number) === 1 => 'AMERICAN_EXPRESS',
            default => null,
        };
    }
}
