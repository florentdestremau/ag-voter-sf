<?php

namespace App\Controller\Participant;

use App\Entity\Participant;
use App\Repository\ParticipantRepository;
use App\Service\ParticipantAccess;
use App\Service\ParticipantClaimer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class ConfirmController extends AbstractController
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
        private readonly ParticipantClaimer $participantClaimer,
        private readonly ParticipantAccess $participantAccess,
    ) {
    }

    /** Confirmation explicite (POST) : un simple GET sur un lien personnel — aperçu de lien, antivirus — ne prend jamais un nom. */
    #[Route('/p/{token}/confirm', name: 'participant_confirm', methods: ['POST'])]
    public function __invoke(string $token, Request $request): Response
    {
        $participant = $this->participantRepository->findByToken($token);
        if (!$participant instanceof Participant) {
            throw $this->createNotFoundException('Participant introuvable.');
        }

        if (!$participant->isClaimed()) {
            $this->participantClaimer->claim($participant);
        }

        // Le détenteur du lien personnel est la personne : l'appareil est lié (y compris pour un 2e appareil).
        $this->participantAccess->bind($request, $participant);

        return $this->redirectToRoute('participant_vote', ['token' => $participant->getToken()]);
    }
}
