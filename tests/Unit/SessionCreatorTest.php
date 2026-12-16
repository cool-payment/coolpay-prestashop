<?php

declare(strict_types=1);

namespace CoolPay\PrestaShop\Tests\Unit;

use CoolPay\Exception\ConflictException;
use CoolPay\Exception\ValidationException;
use CoolPay\PrestaShop\Logger;
use CoolPay\PrestaShop\SessionCreator;
use PHPUnit\Framework\TestCase;

/**
 * Idempotency-Keys of session create: a refused or replayed key moves to the next attempt, at most five per call.
 */
final class SessionCreatorTest extends TestCase
{
    private const NOW = 1800000000;

    /** @var list<string> keys sent */
    private $keys = [];

    /** @var list<callable(string): array<mixed>> answers in order; each gets the key */
    private $answers = [];

    /** @var list<float> */
    private $sleeps = [];

    private function creator(): SessionCreator
    {
        $this->keys = [];

        return new SessionCreator(function (array $params, string $key): array {
            $this->keys[] = $key;
            $answer = array_shift($this->answers);
            self::assertNotNull($answer, 'unexpected request with key ' . $key);

            return $answer($key);
        }, new Logger(static function (): void {
        }, false), function (float $seconds): void {
            $this->sleeps[] = $seconds;
        });
    }

    private static function session(string $id, int $expiresAt): callable
    {
        return static function () use ($id, $expiresAt): array {
            return ['id' => $id, 'token' => 'tok_' . $id, 'mode' => 'sandbox', 'expires_at' => gmdate('Y-m-d\TH:i:s.000\Z', $expiresAt)];
        };
    }

    private static function reusedKey(): callable
    {
        return static function (): array {
            throw new ValidationException('This idempotency key was already used for a different request.', 422, 'validation');
        };
    }

    public function testTheFirstUsableAnswerIsTaken(): void
    {
        $this->answers = [self::session('s-1', self::NOW + 86400)];
        $creator = $this->creator();

        $result = $creator->create([], 'PS-12', 60000, 3, 'sandbox', self::NOW);

        self::assertSame(['PS-12-60000-3'], $this->keys);
        self::assertSame('s-1', $result['id']);
        self::assertSame('tok_s-1', $result['token']);
        self::assertSame(self::NOW + 86400, $result['expires_at']);
        self::assertSame(3, $result['attempt']);
        self::assertSame([], $result['replayed']);
        self::assertSame(3, $creator->lastAttempt());
    }

    public function testAReusedKeyMovesToTheNextAttempt(): void
    {
        $this->answers = [self::reusedKey(), self::reusedKey(), self::session('s-3', self::NOW + 86400)];

        $result = $this->creator()->create([], 'PS-12', 60000, 1, 'sandbox', self::NOW);

        self::assertSame(['PS-12-60000-1', 'PS-12-60000-2', 'PS-12-60000-3'], $this->keys);
        self::assertSame(3, $result['attempt']);
    }

    public function testAReplayedSessionThatIsOverIsKeptAndTheNextAttemptIsUsed(): void
    {
        // CoolPay replays the stored answer of an earlier request with the same key: that session already ended.
        $this->answers = [self::session('s-old', self::NOW - 60), self::session('s-short', self::NOW + 600), self::session('s-new', self::NOW + 86400)];

        $result = $this->creator()->create([], 'PS-12', 60000, 1, 'sandbox', self::NOW);

        self::assertSame('s-new', $result['id']);
        self::assertSame(3, $result['attempt']);
        self::assertCount(2, $result['replayed']);
        self::assertSame('s-old', $result['replayed'][0]->id);
        self::assertSame(self::NOW - 60, $result['replayed'][0]->expiresAt);
        self::assertSame('s-short', $result['replayed'][1]->id);
    }

    public function testAtMostFiveKeysPerCall(): void
    {
        $this->answers = array_fill(0, 5, self::reusedKey());
        $creator = $this->creator();

        try {
            $creator->create([], 'PS-12', 60000, 4, 'sandbox', self::NOW);
            self::fail('expected a RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('after 5 Idempotency-Keys', $e->getMessage());
        }
        self::assertSame(['PS-12-60000-4', 'PS-12-60000-5', 'PS-12-60000-6', 'PS-12-60000-7', 'PS-12-60000-8'], $this->keys);
        self::assertSame(8, $creator->lastAttempt(), 'stored, so the next call starts at 9');
    }

    public function testAKeyStillInProgressIsWaitedFor(): void
    {
        $inProgress = static function (): array {
            throw new ConflictException('A request with this idempotency key is in progress.', 409, 'idempotency_in_progress');
        };
        $this->answers = [$inProgress, $inProgress, self::session('s-1', self::NOW + 86400)];

        $result = $this->creator()->create([], 'PS-12', 60000, 1, 'sandbox', self::NOW);

        self::assertSame(['PS-12-60000-1', 'PS-12-60000-1', 'PS-12-60000-1'], $this->keys);
        self::assertSame([1.0, 1.0], $this->sleeps);
        self::assertSame(1, $result['attempt']);
    }

    public function testOtherRefusalsAreThrown(): void
    {
        $this->answers = [static function (): array {
            throw new ValidationException('Request validation failed', 422, 'validation', ['issues' => [['path' => 'amount', 'message' => 'Too small']]]);
        }];

        $this->expectException(ValidationException::class);
        $this->creator()->create([], 'PS-12', 60000, 1, 'sandbox', self::NOW);
    }
}
