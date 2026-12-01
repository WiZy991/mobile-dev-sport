<?php

declare(strict_types=1);

namespace App\Service\Auth;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Капча не на каждый вход.
 * Обычная SMS уходит без проверки. Задание нужно, если с одного IP или устройства
 * за короткое время много запросов или много разных номеров, либо код вводят неверно.
 * Успешная капча снимает требование с этой пары номер+источник на 12 часов.
 */
final class SmartCaptchaGate
{
    private const WINDOW_SECONDS = 600;
    private const IP_REQUESTS = 8;
    private const IP_PHONES = 6;
    private const DEVICE_REQUESTS = 6;
    private const DEVICE_PHONES = 4;
    private const FAIL_LIMIT = 3;
    private const TRUST_TTL_SECONDS = 43200;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function noteAttempt(Request $request, string $rawPhone): void
    {
        $phone = PhoneNormalizer::toE164($rawPhone);
        if ($phone === null) {
            return;
        }
        $ip = ClientIp::from($request);
        $this->bump('ip.count.' . $this->hash($ip));
        $this->addPhone('ip.phones.' . $this->hash($ip), $phone);
        $device = $this->deviceId($request);
        if ($device === '') {
            return;
        }
        $this->bump('dev.count.' . $this->hash($device));
        $this->addPhone('dev.phones.' . $this->hash($device), $phone);
    }

    public function needsChallenge(Request $request, string $rawPhone): bool
    {
        $phone = PhoneNormalizer::toE164($rawPhone);
        if ($phone === null) {
            return false;
        }
        $ip = ClientIp::from($request);
        $device = $this->deviceId($request);
        if ($this->isTrusted($ip, $device, $phone)) {
            return false;
        }
        if ($this->failureCount($phone) >= self::FAIL_LIMIT) {
            return true;
        }
        if ($this->count('ip.count.' . $this->hash($ip)) >= self::IP_REQUESTS) {
            return true;
        }
        if ($this->phoneCount('ip.phones.' . $this->hash($ip)) >= self::IP_PHONES) {
            return true;
        }
        if ($device === '') {
            return false;
        }

        return $this->count('dev.count.' . $this->hash($device)) >= self::DEVICE_REQUESTS
            || $this->phoneCount('dev.phones.' . $this->hash($device)) >= self::DEVICE_PHONES;
    }

    public function rememberPass(Request $request, string $rawPhone): void
    {
        $phone = PhoneNormalizer::toE164($rawPhone);
        if ($phone === null) {
            return;
        }
        $item = $this->cache->getItem($this->trustKey($phone));
        $item->set([
            'ip' => ClientIp::from($request),
            'device' => $this->deviceId($request),
        ]);
        $item->expiresAfter(self::TRUST_TTL_SECONDS);
        $this->cache->save($item);
        $this->cache->deleteItem($this->failKey($phone));
    }

    public function recordFailure(string $rawPhone): void
    {
        $phone = PhoneNormalizer::toE164($rawPhone);
        if ($phone === null) {
            return;
        }
        $item = $this->cache->getItem($this->failKey($phone));
        $count = $item->isHit() ? (int) $item->get() : 0;
        $item->set($count + 1);
        $item->expiresAfter(3600);
        $this->cache->save($item);
        $this->cache->deleteItem($this->trustKey($phone));
    }

    private function isTrusted(string $ip, string $device, string $phone): bool
    {
        $item = $this->cache->getItem($this->trustKey($phone));
        if (!$item->isHit() || !\is_array($item->get())) {
            return false;
        }
        $row = $item->get();
        if (($row['ip'] ?? '') === $ip) {
            return true;
        }

        return $device !== '' && ($row['device'] ?? '') === $device;
    }

    private function bump(string $suffix): void
    {
        $item = $this->cache->getItem('captcha.' . $suffix);
        $count = $item->isHit() ? (int) $item->get() : 0;
        $item->set($count + 1);
        $item->expiresAfter(self::WINDOW_SECONDS);
        $this->cache->save($item);
    }

    private function count(string $suffix): int
    {
        $item = $this->cache->getItem('captcha.' . $suffix);

        return $item->isHit() ? (int) $item->get() : 0;
    }

    private function addPhone(string $suffix, string $phone): void
    {
        $item = $this->cache->getItem('captcha.' . $suffix);
        $list = $item->isHit() && \is_array($item->get()) ? $item->get() : [];
        $cut = time() - self::WINDOW_SECONDS;
        $fresh = [];
        foreach ($list as $known => $ts) {
            if (\is_string($known) && \is_int($ts) && $ts >= $cut) {
                $fresh[$known] = $ts;
            }
        }
        $fresh[$phone] = time();
        $item->set($fresh);
        $item->expiresAfter(self::WINDOW_SECONDS);
        $this->cache->save($item);
    }

    private function phoneCount(string $suffix): int
    {
        $item = $this->cache->getItem('captcha.' . $suffix);
        if (!$item->isHit() || !\is_array($item->get())) {
            return 0;
        }
        $cut = time() - self::WINDOW_SECONDS;
        $count = 0;
        foreach ($item->get() as $ts) {
            if (\is_int($ts) && $ts >= $cut) {
                ++$count;
            }
        }

        return $count;
    }

    private function failureCount(string $phone): int
    {
        $item = $this->cache->getItem($this->failKey($phone));

        return $item->isHit() ? (int) $item->get() : 0;
    }

    private function deviceId(Request $request): string
    {
        $raw = trim((string) $request->headers->get('X-Device-Id', ''));
        if ($raw === '' || strlen($raw) > 64 || preg_match('/^[A-Za-z0-9._:-]+$/', $raw) !== 1) {
            return '';
        }

        return $raw;
    }

    private function trustKey(string $phone): string
    {
        return 'captcha.trust.' . $this->hash($phone);
    }

    private function failKey(string $phone): string
    {
        return 'captcha.fail.' . $this->hash($phone);
    }

    private function hash(string $value): string
    {
        return hash('sha256', $value);
    }
}
