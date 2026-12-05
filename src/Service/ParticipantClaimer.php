<?php

namespace App\Service;

use App\Entity\Participant;
use App\Repository\ParticipantRepository;
use Psr\Log\LoggerInterface;

/** Prend un nom de façon atomique, puis prévient l'admin et les pages ouvertes. */
class ParticipantClaimer
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
        private readonly SessionMercurePublisher $sessionMercurePublisher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return bool false si quelqu'un d'autre a pris le nom entre-temps */
    public function claim(Participant $participant): bool
    {
        if (!$this->participantRepository->claim($participant)) {
            return false;
        }

        try {
            $session = $participant->getSession();
            $this->sessionMercurePublisher->publishAdminReload($session);
            $this->sessionMercurePublisher->publishParticipantReload($session);
        } catch (\Throwable $throwable) {
            $this->logger->error('Failed to publish Mercure update: '.$throwable->getMessage());
        }

        return true;
    }
}
