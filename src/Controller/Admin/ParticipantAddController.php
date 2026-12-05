<?php

namespace App\Controller\Admin;

use App\Entity\Participant;
use App\Repository\SessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class ParticipantAddController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly SessionRepository $sessionRepository)
    {
    }

    /** Ajoute un ou plusieurs participants : un nom par ligne (les doublons sont ignorés). */
    #[Route('/admin/sessions/{id}/add-participant', name: 'admin_add_participant', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function __invoke(int $id, Request $request): Response
    {
        $session = $this->sessionRepository->find($id);

        if ($session && !$session->isClosed()) {
            $existing = [];
            foreach ($session->getParticipants() as $participant) {
                $existing[mb_strtolower((string) $participant->getName())] = true;
            }

            $lines = preg_split('/\R/', (string) $request->request->get('names', $request->request->get('name', ''))) ?: [];
            foreach ($lines as $line) {
                $name = trim($line);
                $key = mb_strtolower($name);
                if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || isset($existing[$key])) {
                    continue;
                }

                $existing[$key] = true;
                $participant = new Participant();
                $participant->setName($name);
                $participant->setSession($session);
                $this->entityManager->persist($participant);
            }

            $this->entityManager->flush();
        }

        return $this->redirectToRoute('admin_session_show', ['id' => $id]);
    }
}
