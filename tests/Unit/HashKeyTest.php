<?php

namespace CashierQnbpay\Tests\Unit;

use CashierQnbpay\Api\HashKey;
use PHPUnit\Framework\TestCase;

class HashKeyTest extends TestCase
{
    public function test_round_trip_and_format(): void
    {
        $hash = new HashKey('b46a67571aa1e7ef5641dc3fa6f1712a');

        for ($i = 0; $i < 50; $i++) {
            $key = $hash->generate(['10.50', 1, 'TRY', '$2y$10$merchant', 'INV-'.$i]);

            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}:[0-9a-f]{4}:[A-Za-z0-9+_=]+$/', $key);
            $this->assertStringNotContainsString('/', $key);
            $this->assertSame('10.50|1|TRY|$2y$10$merchant|INV-'.$i, $hash->decrypt($key));
        }
    }

    public function test_decrypts_a_post_back_recorded_on_the_test_host(): void
    {
        // The public test merchant's app secret (apidocs.qnbpay.com.tr, "Test Üye İşyeri Bilgileri")
        // and the hash_key QNBpay posted after a 3D payment on 2026-12-14.
        $hash = new HashKey('61d97b2cac247069495be4b16f8604db');

        $this->assertSame(
            ['status' => '1', 'total' => '11.00', 'invoice_id' => 'cq3f4a4478dec', 'order_id' => '63932867292904426796335', 'currency' => 'TRY'],
            $hash->decryptPayment('d761d8f2a61c34a2:77c1:5sQsqfNPG8e9NOXssSx7FZWE1GI4g8mc4DtrTs1d3+MUNnZ6NVb1G9SouJSIhng8EYJADYWkWsL20XgJW2otvw=='),
        );
    }

    public function test_invalid_hashes(): void
    {
        $hash = new HashKey('secret');

        $this->assertNull($hash->decrypt(null));
        $this->assertNull($hash->decrypt('garbage'));
        $this->assertNull((new HashKey('other-secret'))->decryptPayment($hash->generate(['1', '10', 'INV', 'VP', 'TRY'])));
        $this->assertSame('a|b', $hash->decrypt(rawurlencode($hash->generate(['a', 'b']))));
    }
}
