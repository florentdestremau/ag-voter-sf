<?php

namespace App\Controller\Participant;

use App\Entity\Participant;
use App\Repository\ParticipantRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class LeaveController extends AbstractController
{
    public function __construct(private readonly ParticipantRepository $participantRepository, private readonly EntityManagerInterface $entityManager)
    {
    }

    #[Route('/p/{token}/leave', name: 'participant_leave', methods: ['POST'])]
    public function __invoke(string $token, Request $request): Response
    {
        $participant = $this->participantRepository->findByToken($token);
        if ($participant instanceof Participant) {
            $sessionToken = $participant->getSession()->getToken();
            // Le participant reste dans la liste (et garde ses votes) : seul son nom est libéré.
            $participant->release();
            $this->entityManager->flush();
            $request->getSession()->remove('participant_token_'.$sessionToken);

            return $this->redirectToRoute('session_join', ['token' => $sessionToken]);
        }

        return $this->redirectToRoute('admin_index');
    }
}
