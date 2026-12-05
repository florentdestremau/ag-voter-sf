<?php

namespace App\Controller\Participant;

use App\Entity\Participant;
use App\Repository\ParticipantRepository;
use App\Service\ParticipantAccess;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class LeaveController extends AbstractController
{
    public function __construct(private readonly ParticipantRepository $participantRepository, private readonly EntityManagerInterface $entityManager, private readonly ParticipantAccess $participantAccess)
    {
    }

    #[Route('/p/{token}/leave', name: 'participant_leave', methods: ['POST'])]
    public function __invoke(string $token, Request $request): Response
    {
        $participant = $this->participantRepository->findByToken($token);
        if (!$participant instanceof Participant) {
            return $this->redirectToRoute('home');
        }

        // Seul l'appareil lié à ce participant peut libérer le nom.
        if (!$this->participantAccess->isBound($request, $participant)) {
            return $this->redirectToRoute('participant_vote', ['token' => $token]);
        }

        $session = $participant->getSession();
        // Le participant reste dans la liste (et garde ses votes) : seul son nom est libéré, et son lien est révoqué.
        $participant->release();
        $this->entityManager->flush();
        $this->participantAccess->unbind($request, $session);

        return $this->redirectToRoute('session_join', ['token' => $session->getToken()]);
    }
}
