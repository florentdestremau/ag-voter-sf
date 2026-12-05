<?php

namespace App\Controller\Participant;

use App\Entity\Participant;
use App\Entity\Session;
use App\Repository\ParticipantRepository;
use App\Repository\SessionRepository;
use App\Service\ParticipantAccess;
use App\Service\ParticipantClaimer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class JoinController extends AbstractController
{
    public function __construct(
        private readonly SessionRepository $sessionRepository,
        private readonly ParticipantRepository $participantRepository,
        private readonly ParticipantClaimer $participantClaimer,
        private readonly ParticipantAccess $participantAccess,
    ) {
    }

    #[Route('/s/{token}', name: 'session_join')]
    public function __invoke(string $token, Request $request): Response
    {
        $session = $this->sessionRepository->findByToken($token);
        if (!$session instanceof Session) {
            throw $this->createNotFoundException('Session introuvable.');
        }

        if ($session->isClosed()) {
            return $this->render('participant/closed.html.twig', ['session' => $session]);
        }

        // Déjà identifié sur cet appareil : retour direct à son espace de vote.
        $knownToken = $this->participantAccess->boundToken($request, $session);
        if (null !== $knownToken) {
            $known = $this->participantRepository->findByToken($knownToken);
            if ($known instanceof Participant && $known->getSession() === $session && $known->isClaimed()) {
                return $this->redirectToRoute('participant_vote', ['token' => $known->getToken()]);
            }

            $this->participantAccess->unbind($request, $session);
        }

        $error = null;
        if ($request->isMethod('POST')) {
            $participant = $this->participantRepository->find((int) $request->request->getString('participant'));

            if (!$participant instanceof Participant || $participant->getSession() !== $session) {
                $error = 'Merci de choisir votre nom dans la liste.';
            } elseif (!$this->participantClaimer->claim($participant)) {
                $error = \sprintf('« %s » vient d\'être choisi par quelqu\'un d\'autre. Si c\'est une erreur, prévenez l\'organisateur.', $participant->getName());
            } else {
                $this->participantAccess->bind($request, $participant);

                return $this->redirectToRoute('participant_vote', ['token' => $participant->getToken()]);
            }
        }

        // 422 sur erreur : Turbo n'affiche la réponse d'un formulaire (sans redirection) que pour un code 4xx/5xx.
        return $this->render('participant/join.html.twig', [
            'session' => $session,
            'participants' => $this->participantRepository->findBySessionOrderedByName($session),
            'error' => $error,
        ], new Response('', null !== $error ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/s/{token}/list', name: 'session_join_list', methods: ['GET'])]
    public function list(string $token): Response
    {
        $session = $this->sessionRepository->findByToken($token);
        if (!$session instanceof Session) {
            throw $this->createNotFoundException('Session introuvable.');
        }

        return $this->render('participant/_join_list.html.twig', [
            'session' => $session,
            'participants' => $this->participantRepository->findBySessionOrderedByName($session),
        ]);
    }
}
