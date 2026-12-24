<?php

declare(strict_types=1);

namespace AlexandreBulete\DddStripeBridge\Tests;

use AlexandreBulete\DddStripeBridge\StripeSignature;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StripeSignatureTest extends TestCase
{
    private const string SECRET = 'whsec_test';
    private const string PAYLOAD = '{"type":"checkout.session.completed"}';

    #[Test]
    public function a_signature_made_with_the_secret_is_valid(): void
    {
        self::assertTrue(StripeSignature::isValid(self::PAYLOAD, self::header(1000), self::SECRET, 1010));
    }

    #[Test]
    public function any_of_several_signatures_may_match(): void
    {
        self::assertTrue(StripeSignature::isValid(self::PAYLOAD, 't=1000,v1=deadbeef,'.substr(self::header(1000), 7), self::SECRET, 1000));
    }

    #[Test]
    public function another_secret_another_body_or_an_old_one_are_refused(): void
    {
        self::assertFalse(StripeSignature::isValid(self::PAYLOAD, self::header(1000), 'whsec_other', 1000));
        self::assertFalse(StripeSignature::isValid('{}', self::header(1000), self::SECRET, 1000));
        self::assertFalse(StripeSignature::isValid(self::PAYLOAD, self::header(1000), self::SECRET, 1000 + StripeSignature::TOLERANCE + 1));
        self::assertFalse(StripeSignature::isValid(self::PAYLOAD, 'garbage', self::SECRET, 1000));
        self::assertFalse(StripeSignature::isValid(self::PAYLOAD, self::header(1000), '', 1000));
    }

    private static function header(int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.self::PAYLOAD, self::SECRET);
    }
}
