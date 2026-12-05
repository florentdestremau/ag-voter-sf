<?php

namespace App\Tests\Support;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\Update;

/**
 * Hub Mercure de test : n'envoie rien, mémorise les mises à jour publiées.
 * Le stockage est statique car le noyau est redémarré entre deux requêtes d'un client de test.
 */
final class RecordingHub implements HubInterface
{
    /** @var list<Update> */
    private static array $updates = [];

    public function __construct(private readonly HubInterface $inner)
    {
    }

    public static function reset(): void
    {
        self::$updates = [];
    }

    /** @return list<Update> */
    public static function updates(): array
    {
        return self::$updates;
    }

    /** @return list<string> sujets publiés, dans l'ordre, doublons conservés */
    public static function topics(): array
    {
        $topics = [];
        foreach (self::$updates as $update) {
            foreach ($update->getTopics() as $topic) {
                $topics[] = $topic;
            }
        }

        return $topics;
    }

    /** @return list<Update> */
    public static function updatesFor(string $topic): array
    {
        return array_values(array_filter(
            self::$updates,
            static fn (Update $update): bool => \in_array($topic, $update->getTopics(), true),
        ));
    }

    public function getPublicUrl(): string
    {
        return $this->inner->getPublicUrl();
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->inner->getFactory();
    }

    public function publish(Update $update): string
    {
        self::$updates[] = $update;

        return 'urn:uuid:test-'.\count(self::$updates);
    }
}
