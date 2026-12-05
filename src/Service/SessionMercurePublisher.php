<?php

namespace App\Service;

use App\Entity\Participant;
use App\Entity\Session;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Publie uniquement des signaux « recharge-toi » sur Mercure, jamais de contenu.
 *
 * Le hub Mercure est lisible anonymement : tout ce qui y transite est public. Les données (noms, liens
 * personnels, décomptes de votes) sont donc rechargées par chaque navigateur depuis une route applicative
 * (protégée par l'authentification admin ou par le token du participant).
 */
class SessionMercurePublisher
{
    public function __construct(private readonly HubInterface $hub)
    {
    }

    /** Sujet écouté par la page admin d'une session (non devinable : basé sur le token de la session). */
    public static function adminTopic(Session $session): string
    {
        return \sprintf('session/%s/admin-events', $session->getToken());
    }

    /** Les blocs « participants » et « votes » de la page admin doivent se recharger. */
    public function publishAdminReload(Session $session): void
    {
        $this->publishReload(self::adminTopic($session));
    }

    /** Les pages des membres (écran de vote, choix du nom) doivent se recharger. */
    public function publishParticipantReload(Session $session): void
    {
        $this->publishReload(\sprintf('session/%s/participant-events', $session->getId()));
    }

    /** Les pages ouvertes par ce participant (autres onglets, autres appareils) doivent se recharger. */
    public function publishParticipantEvent(Participant $participant): void
    {
        $this->publishReload(\sprintf('participant/%s/events', $participant->getId()));
    }

    private function publishReload(string $topic): void
    {
        $this->hub->publish(new Update($topic, '{"type":"reload"}'));
    }
}
