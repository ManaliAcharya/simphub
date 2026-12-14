<?php

namespace Tests\Unit;

use Modules\Inbound\Services\CardPresent\CardPresentSigner as Signer;
use PHPUnit\Framework\TestCase;

/** TerminalHub's signing test vectors (SimpHub-Signing-Test-Vectors_v2026.12.10.1). */
class CardPresentSignerTest extends TestCase
{
    private const TH_VECTOR = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEPmxbQ/2zxUoOCk6iUKdIDtulF3N9\np9QEZFlHjvylA9KLBxXGqYe+nsHWV/aw5kLiPi8q9jZSJZtwf28Yo6B8cA==\n-----END PUBLIC KEY-----\n";

    private const SH_VECTOR = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEmCah36Kj93RufTa8EFURYz0hDXAB\nIjDF+uD2Nw467x4sDyOYwg2NhRSAFcd/ZPtlLkvaF5nsPbbja6haEIOrtg==\n-----END PUBLIC KEY-----\n";

    private const CLIENT = 'thc_EXAMPLE0000000000000000000000000000000000';

    private const NONCE = 'c71e0b4d9a2f6e8c3b5d7f9a1c3e5b7d';

    public function test_query_and_body_hashes(): void
    {
        $this->assertSame('limit=50&needs_review=true&status=approved', Signer::canonicalQuery(['limit' => 50, 'status' => 'approved', 'needs_review' => true]));
        $this->assertSame('limit=5', Signer::canonicalQuery(['limit' => 5, 'status' => '', 'cursor' => null]));
        $this->assertSame('474c94917223cff4d6539bfd62daf07bf13127a067146530d91bbb6a714b1a9f', Signer::bodyHash('{"type":"sale","amount_cents":150000}'));
        $this->assertSame('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', Signer::bodyHash(''));
    }

    public function test_request_text_matches_vector_1(): void
    {
        $text = Signer::requestText('POST', '/v1/cp/merchants/sm_4821/payments', '', self::CLIENT, '1796310000', self::NONCE, 'order-4821-attempt-1', '{"type":"sale","amount_cents":150000}');

        $this->assertTrue(Signer::verify($text, 'MEUCIQCYTf4T3qQ7KlRcEhIglrxIoHLgs6etwrEnk2HLEGV0DwIgCeEf/5fjF4oC9bkfSbEqr2eJajYOa5rs1y2n+VXkmY8=', self::SH_VECTOR));
    }

    public function test_response_webhook_callback_and_quote_vectors(): void
    {
        // The vectors give the body hash, not the body: rebuild each text around it.
        $withHash = fn (string $text, string $hash) => substr($text, 0, strrpos($text, "\n") + 1).$hash;

        $response = $withHash(Signer::responseText(201, 'POST', '/v1/cp/merchants/sm_4821/payments', self::NONCE, self::CLIENT, '1796310001', ''), '904d2789bf1e8f9cc853bbad59db0277932f38ed77c201d0797dad84c761ed5d');
        $this->assertTrue(Signer::verify($response, 'MEYCIQC8EgVInOLQq54yfrdCqN0EOKPfLl9K76cZfiFBIznDfgIhAICfUqceCiBusxcEXYn+fyWLk0KsTEziEivV4+Se1otu', self::TH_VECTOR));

        $webhook = $withHash(Signer::webhookText('evt_01JDM3Q8F2K6N9R3T5V7X9Z1B3', 1796310000, ''), '8c32a3d0a33874adad463b52863bbae9ade90b82663b6e9edf3d8d262a9d61d0');
        $this->assertTrue(Signer::verify($webhook, 'MEUCIQCxKgZINhjCxLuRw7sAztWOv4aPL9nmweQcX7LQIzAraAIgFwGIKi/0xQh0QAg3b2YujKuxgCyYXjrMz5pO9qLJgW8=', self::TH_VECTOR));

        $callback = $withHash(Signer::callbackText('q_01JDQ6EXAMPLE', 'POST', '/price', 1796310000, ''), 'b313f14172a2388eb2310e6446ee90615ea72bc25f8f0d2f20b499be951cdfca');
        $this->assertTrue(Signer::verify($callback, 'MEQCIDI6wtDJBQvMqzX9tPGILU7l5wifsIN8/Y1/w36Xcz57AiA0Nk9X6C4mDyInvN2vbjbaZCWGZZRPVHPWsRbwvn+KyQ==', self::TH_VECTOR));

        $quote = $withHash(Signer::quoteText('q_01JDQ6EXAMPLE', 1796310000, ''), '52fd67b1292b1c83844f679d806e43c5d9b0aa77ca98db2aaba9ac2171e3e4ba');
        $this->assertTrue(Signer::verify($quote, 'MEUCIQCOhQ5mhthfRaGpgCx1JJewXJ8IrjvlVjDQi0ig5f+GKQIgUMxDL63deOzML2gvbEOmE7vdKDLk0I4US39acqPRe0Y=', self::SH_VECTOR));

        // A changed text no longer verifies.
        $this->assertFalse(Signer::verify($quote.'0', 'MEUCIQCOhQ5mhthfRaGpgCx1JJewXJ8IrjvlVjDQi0ig5f+GKQIgUMxDL63deOzML2gvbEOmE7vdKDLk0I4US39acqPRe0Y=', self::SH_VECTOR));
    }

    public function test_instruction_vector_8_and_round_trip(): void
    {
        $token  = 'eyJhbGciOiJFUzI1NiIsImtpZCI6InNoa192ZWN0b3IifQ.eyJ2IjoxLCJpbnMiOiJpbnNfMDFKRE0yUTRTNlU4VzBZMkE0QzZFOEcwSjIiLCJ0eXBlIjoic2FsZSIsInNtaWQiOiJzbV80ODIxIiwibWlkIjoiOTk5OTk5MDAwMDAxIiwicG9zIjoicG9zXzAxSkRLNFY4UjJNNlE5VDNXNVk3WjFBM0M1IiwiYW1vdW50X2NlbnRzIjoxNTAwMDAsImZlZV9jZW50cyI6NTI1MCwidG90YWxfY2VudHMiOjE1NTI1MCwiY3VycmVuY3kiOiJVU0QiLCJpbnZvaWNlX2lkIjoiMTQyIiwib3JpZ2luYWxfcGF5bWVudF9pZCI6bnVsbCwiaWF0IjoxNzk2MzEwMDAwLCJleHAiOjE3OTYzMTE4MDB9.RXsxFpY8ZdE9aWx4ncgfNoIp9u-rK_Hjvi04irGcqciEExpzbGGF4YfxbAeWep5AhB-XoTPk_gq80gTBl8yKfw';
        $claims = Signer::verifyInstruction($token, self::SH_VECTOR);

        $this->assertNotNull($claims);
        $this->assertSame('sale', $claims['type']);
        $this->assertSame(155250, $claims['total_cents']);
        // Our encoding of the same claims is byte-for-byte the vector's payload.
        $this->assertSame(explode('.', $token)[1], Signer::base64url(json_encode($claims, JSON_UNESCAPED_SLASHES)));

        [$private, $public] = self::keyPair();
        $ours = Signer::instruction($claims, $private, 'shk_vector');
        $this->assertSame(explode('.', $token)[0], explode('.', $ours)[0], 'header {"alg":"ES256","kid":...}');
        $this->assertSame($claims, Signer::verifyInstruction($ours, $public));
        $this->assertNull(Signer::verifyInstruction($ours, self::SH_VECTOR), 'another key must not verify');
    }

    public function test_signature_header_parsing_and_key_rotation(): void
    {
        [$private, $public] = self::keyPair();
        $now  = 1796310000;
        $text = Signer::webhookText('evt_1', $now, '{}');
        $sig  = Signer::sign($text, $private);

        // Two kid/es256 pairs during a key change: either may verify.
        $header = "t={$now},kid=thk_old,es256=AAAA,kid=thk_new,es256={$sig}";
        $check  = Signer::verifySignatureHeader($header, ['thk_old' => self::TH_VECTOR, 'thk_new' => $public], fn ($t) => Signer::webhookText('evt_1', $t, '{}'), $now);
        $this->assertTrue($check['ok']);
        $this->assertSame('thk_new', $check['kid']);

        $late = Signer::verifySignatureHeader($header, ['thk_new' => $public], fn ($t) => Signer::webhookText('evt_1', $t, '{}'), $now + 301);
        $this->assertSame('clock_skew', $late['reason']);

        $unknownKey = Signer::verifySignatureHeader("t={$now},kid=thk_x,es256={$sig}", ['thk_new' => $public], fn ($t) => Signer::webhookText('evt_1', $t, '{}'), $now);
        $this->assertSame('signature_invalid', $unknownKey['reason']);
    }

    public function test_der_raw_conversion_round_trips(): void
    {
        [$private] = self::keyPair();
        for ($i = 0; $i < 20; $i++) {
            $der = base64_decode(Signer::sign('text '.$i, $private));
            $this->assertSame($der, Signer::rawToDer(Signer::derToRaw($der)));
            $this->assertSame(64, strlen(Signer::derToRaw($der)));
        }
    }

    /** @return array{0: string, 1: string} a fresh P-256 private and public key (PEM) */
    public static function keyPair(): array
    {
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
        // Windows PHP needs its bundled openssl.cnf to make keys.
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (is_file($cnf)) {
            $options['config'] = $cnf;
        }
        $key = openssl_pkey_new($options);
        openssl_pkey_export($key, $private, null, $options);

        return [$private, openssl_pkey_get_details($key)['key']];
    }
}
