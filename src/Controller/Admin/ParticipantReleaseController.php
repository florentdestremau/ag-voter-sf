<?php

namespace App\Controller\Admin;

use App\Repository\ParticipantRepository;
use App\Repository\SessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class ParticipantReleaseController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly SessionRepository $sessionRepository, private readonly ParticipantRepository $participantRepository)
    {
    }

    /** Libère un nom pris par erreur : la personne retournera sur la liste pour se désigner à nouveau. */
    #[Route('/admin/sessions/{id}/release-participant/{pid}', name: 'admin_release_participant', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function __invoke(int $id, int $pid): Response
    {
        $session = $this->sessionRepository->find($id);
        $participant = $this->participantRepository->find($pid);
        if ($session && $participant && $participant->getSession() === $session) {
            $participant->release();
            $this->entityManager->flush();
        }

        return $this->redirectToRoute('admin_session_show', ['id' => $id]);
    }
}
