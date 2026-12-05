<?php

namespace App\Controller\Admin;

use App\Entity\Question;
use App\Entity\Session;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;

class SessionCloseController extends AbstractController
{
    #[Route('/admin/sessions/{id}/close', name: 'admin_session_close', methods: ['POST'])]
    #[IsCsrfTokenValid('submit', tokenKey: '_csrf_token')]
    public function __invoke(Session $session, EntityManagerInterface $entityManager): Response
    {
        if ($session->isActive()) {
            foreach ($session->getQuestions() as $question) {
                if ($question->isActive()) {
                    $question->setStatus(Question::STATUS_CLOSED);
                }
            }

            $session->setStatus(Session::STATUS_CLOSED);
            $entityManager->flush();
            $this->addFlash('success', 'Session fermée.');
        }

        return $this->redirectToRoute('admin_session_show', ['id' => $session->getId()]);
    }
}
