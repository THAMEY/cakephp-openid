<?php
declare(strict_types=1);

namespace Thamey\OpenId;

use Cake\Http\Session;
use Cake\I18n\DateTime;

/**
 * Pending logins of a session, keyed by `state`.
 */
class StateStore
{
    public const MAX_ENTRIES = 10;

    private const SESSION_KEY = 'OpenId.states';

    /**
     * @param \Cake\Http\Session $session Session.
     */
    public function __construct(private Session $session)
    {
    }

    /**
     * @param string $state State value.
     * @param array{nonce: string, verifier: string, target: array<mixed>|string} $entry Login data.
     * @param int $ttl Lifetime in seconds.
     * @return void
     */
    public function add(string $state, array $entry, int $ttl): void
    {
        $entries = $this->pending();
        $entries[$state] = $entry + ['expires' => DateTime::now()->getTimestamp() + $ttl];
        $this->session->write(self::SESSION_KEY, array_slice($entries, -self::MAX_ENTRIES, null, true));
    }

    /**
     * Returns and removes an entry.
     *
     * @param mixed $state State value from the request.
     * @return array{nonce: string, verifier: string, target: array<mixed>|string, expires: int}|null
     */
    public function consume(mixed $state): ?array
    {
        $entries = $this->pending();
        if (!is_string($state) || !isset($entries[$state])) {
            return null;
        }
        $entry = $entries[$state];
        unset($entries[$state]);
        $this->session->write(self::SESSION_KEY, $entries);

        return $entry;
    }

    /**
     * @return array<string, array{nonce: string, verifier: string, target: array<mixed>|string, expires: int}>
     */
    private function pending(): array
    {
        $now = DateTime::now()->getTimestamp();

        return array_filter(
            (array)$this->session->read(self::SESSION_KEY),
            fn(array $entry): bool => $entry['expires'] > $now,
        );
    }
}
