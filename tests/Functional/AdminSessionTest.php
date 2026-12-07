<?php

namespace App\Tests\Functional;

use App\Entity\Choice;
use App\Entity\Participant;
use App\Entity\Question;
use App\Entity\Session;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserProviderInterface;

final class AdminSessionTest extends WebTestCase
{
    /** Jeton CSRF sans état : seul compte ici le format (longueur) ; la protection vérifie l'en-tête Origin. */
    private const string CSRF = 'test-csrf-token-0123456789abcdef';

    private function getAdminClient(): KernelBrowser
    {
        $kernelBrowser = self::createClient();
        $provider = self::getContainer()->get('security.user.provider.concrete.admin_provider');
        $this->assertInstanceOf(UserProviderInterface::class, $provider);

        $kernelBrowser->loginUser(
            $provider->loadUserByIdentifier('admin'),
            'admin'
        );

        // Le navigateur envoie l'en-tête Origin ; c'est ce que contrôle la protection CSRF sans état.
        $kernelBrowser->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        return $kernelBrowser;
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    // -------------------------------------------------------------------------
    // Authentification
    // -------------------------------------------------------------------------

    public function testAdminIndexRequiresAuth(): void
    {
        $kernelBrowser = self::createClient();
        $kernelBrowser->request(Request::METHOD_GET, '/admin');
        $this->assertResponseRedirects('/login');
    }

    public function testAdminIndexWithAuth(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $kernelBrowser->request(Request::METHOD_GET, '/admin');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Sessions de vote');
    }

    // -------------------------------------------------------------------------
    // Sessions
    // -------------------------------------------------------------------------

    public function testCreateSession(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $kernelBrowser->request(Request::METHOD_GET, '/admin/sessions/new');
        $this->assertResponseIsSuccessful();

        $kernelBrowser->submitForm('Créer', ['session[name]' => 'AG de test fonctionnel']);
        $this->assertResponseRedirects();
        $kernelBrowser->followRedirect();

        $this->assertSelectorTextContains('h1', 'AG de test fonctionnel');
        $this->assertSelectorTextContains('body', 'En attente');
    }

    public function testCreateSessionWithEmptyNameShowsError(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $kernelBrowser->request(Request::METHOD_GET, '/admin/sessions/new');

        $kernelBrowser->submitForm('Créer', ['session[name]' => '']);

        // Reste sur le formulaire (pas de redirect) avec 422 Unprocessable Content
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('/admin/sessions/new', $kernelBrowser->getRequest()->getRequestUri());
    }

    public function testOpenSession(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session à ouvrir');

        $em->persist($session);
        $em->flush();

        $id = $session->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/open', $id), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects('/admin/sessions/'.$id);

        $fresh = $em->find(Session::class, $id);
        $this->assertInstanceOf(Session::class, $fresh);
        $this->assertSame(Session::STATUS_ACTIVE, $fresh->getStatus());
    }

    public function testCloseSession(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session à fermer');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);
        $em->flush();

        $id = $session->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/close', $id), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects('/admin/sessions/'.$id);

        $fresh = $em->find(Session::class, $id);
        $this->assertInstanceOf(Session::class, $fresh);
        $this->assertSame(Session::STATUS_CLOSED, $fresh->getStatus());
    }

    public function testOpenSessionTransitionPendingToActive(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Transition');

        $em->persist($session);
        $em->flush();

        $id = $session->getId();

        $this->assertSame(Session::STATUS_PENDING, $session->getStatus());
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/open', $id), ['_csrf_token' => self::CSRF]);
        $fresh = $em->find(Session::class, $id);
        $this->assertInstanceOf(Session::class, $fresh);
        $this->assertSame(Session::STATUS_ACTIVE, $fresh->getStatus());
    }

    // -------------------------------------------------------------------------
    // Questions
    // -------------------------------------------------------------------------

    public function testCreateQuestion(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session questions');

        $em->persist($session);
        $em->flush();

        $id = $session->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_GET, \sprintf('/admin/sessions/%s/questions/new', $id));
        $this->assertResponseIsSuccessful();

        $kernelBrowser->submitForm('Enregistrer', [
            'question[text]' => 'Approuvez-vous le rapport ?',
            'question[choices][0][text]' => 'Pour',
            'question[choices][1][text]' => 'Contre',
            'question[choices][2][text]' => 'Abstention',
        ]);

        $this->assertResponseRedirects('/admin/sessions/'.$id);
        $kernelBrowser->followRedirect();
        $this->assertSelectorTextContains('body', 'Approuvez-vous le rapport ?');
    }

    public function testQuestionFormPreloadsPourContreAbstention(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session preload');

        $em->persist($session);
        $em->flush();

        $id = $session->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_GET, \sprintf('/admin/sessions/%s/questions/new', $id));
        $this->assertResponseIsSuccessful();
        $this->assertInputValueSame('question[choices][0][text]', 'Pour');
        $this->assertInputValueSame('question[choices][1][text]', 'Contre');
        $this->assertInputValueSame('question[choices][2][text]', 'Abstention');
    }

    public function testActivateQuestion(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session activation');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('Question à activer');
        $question->addChoice(new Choice()->setText('Oui')->setOrderIndex(0));
        $question->addChoice(new Choice()->setText('Non')->setOrderIndex(1));

        $em->persist($question);
        $em->flush();

        $sid = $session->getId();
        $qid = $question->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/activate', $sid, $qid), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects('/admin/sessions/'.$sid);

        $fresh = $em->find(Question::class, $qid);
        $this->assertInstanceOf(Question::class, $fresh);
        $this->assertSame(Question::STATUS_ACTIVE, $fresh->getStatus());
    }

    public function testCloseQuestion(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session close question');
        $session->setStatus(Session::STATUS_ACTIVE);

        $em->persist($session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('Question active');
        $question->setStatus(Question::STATUS_ACTIVE);
        $question->addChoice(new Choice()->setText('Oui')->setOrderIndex(0));
        $question->addChoice(new Choice()->setText('Non')->setOrderIndex(1));

        $em->persist($question);
        $em->flush();

        $sid = $session->getId();
        $qid = $question->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/close', $sid, $qid), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects('/admin/sessions/'.$sid);

        $fresh = $em->find(Question::class, $qid);
        $this->assertInstanceOf(Question::class, $fresh);
        $this->assertSame(Question::STATUS_CLOSED, $fresh->getStatus());
    }

    public function testDeletePendingQuestion(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session delete');

        $em->persist($session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('À supprimer');
        $question->addChoice(new Choice()->setText('Oui')->setOrderIndex(0));
        $question->addChoice(new Choice()->setText('Non')->setOrderIndex(1));

        $em->persist($question);
        $em->flush();

        $sid = $session->getId();
        $qid = $question->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/delete', $sid, $qid), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects('/admin/sessions/'.$sid);

        $this->assertNotInstanceOf(Question::class, $em->find(Question::class, $qid));
    }

    public function testCannotActivateQuestionOnPendingSession(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session(); // status = pending
        $session->setName('Session pending');

        $em->persist($session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('Question');
        $question->addChoice(new Choice()->setText('Oui')->setOrderIndex(0));
        $question->addChoice(new Choice()->setText('Non')->setOrderIndex(1));

        $em->persist($question);
        $em->flush();

        $sid = $session->getId();
        $qid = $question->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/activate', $sid, $qid), ['_csrf_token' => self::CSRF]);

        $fresh = $em->find(Question::class, $qid);
        $this->assertInstanceOf(Question::class, $fresh);
        $this->assertSame(Question::STATUS_PENDING, $fresh->getStatus());
    }

    /**
     * @param list<string> $texts
     *
     * @return array{Session, list<Question>}
     */
    private function createSessionWithQuestions(string $status, array $texts): array
    {
        $em = $this->em();
        $session = new Session();
        $session->setName('Session ordre');
        $session->setStatus($status);

        $em->persist($session);

        $questions = [];
        foreach ($texts as $i => $text) {
            $question = new Question();
            $question->setSession($session);
            $question->setText($text);
            $question->setOrderIndex($i);
            $question->addChoice(new Choice()->setText('Oui')->setOrderIndex(0));
            $em->persist($question);
            $questions[] = $question;
        }

        $em->flush();
        // Comme en production, chaque requête relira la session et ses questions depuis la base.
        $em->clear();

        return [$session, $questions];
    }

    /**
     * Relit l'ordre en base : deux appels successifs peuvent donner des résultats différents.
     *
     * @return list<string>
     *
     * @phpstan-impure
     */
    private function questionTextsInOrder(int $sessionId): array
    {
        $em = $this->em();
        $em->clear();

        $questions = $em->getRepository(Question::class)->findBy(['session' => $sessionId], ['orderIndex' => 'ASC']);

        return array_map(static fn (Question $q): string => $q->getText(), $questions);
    }

    public function testDisableAndReenablePendingQuestion(): void
    {
        $kernelBrowser = $this->getAdminClient();
        [$session, [$question]] = $this->createSessionWithQuestions(Session::STATUS_ACTIVE, ['Q1']);
        $sid = (int) $session->getId();
        $qid = (int) $question->getId();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/toggle', $sid, $qid), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects('/admin/sessions/'.$sid);

        $this->em()->clear();
        $fresh = $this->em()->find(Question::class, $qid);
        $this->assertInstanceOf(Question::class, $fresh);
        $this->assertTrue($fresh->isDisabled());

        // Une question désactivée ne peut pas être activée, et la page n'offre plus le bouton.
        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/activate', $sid, $qid), ['_csrf_token' => self::CSRF]);
        $this->em()->clear();
        $fresh = $this->em()->find(Question::class, $qid);
        $this->assertInstanceOf(Question::class, $fresh);
        $this->assertSame(Question::STATUS_PENDING, $fresh->getStatus());

        $kernelBrowser->request(Request::METHOD_GET, '/admin/sessions/'.$sid);
        $this->assertSelectorTextContains('#question-'.$qid, 'Désactivée');
        $this->assertSelectorNotExists(\sprintf('#question-%s form[action$="/activate"]', $qid));

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/toggle', $sid, $qid), ['_csrf_token' => self::CSRF]);
        $this->em()->clear();
        $fresh = $this->em()->find(Question::class, $qid);
        $this->assertInstanceOf(Question::class, $fresh);
        $this->assertFalse($fresh->isDisabled());
    }

    public function testCannotDisableClosedQuestion(): void
    {
        $kernelBrowser = $this->getAdminClient();
        [$session, [$question]] = $this->createSessionWithQuestions(Session::STATUS_ACTIVE, ['Q1']);
        $question = $this->em()->find(Question::class, $question->getId());
        $this->assertInstanceOf(Question::class, $question);
        $question->setStatus(Question::STATUS_CLOSED);
        $this->em()->flush();

        $sid = (int) $session->getId();
        $qid = (int) $question->getId();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/toggle', $sid, $qid), ['_csrf_token' => self::CSRF]);

        $this->em()->clear();
        $fresh = $this->em()->find(Question::class, $qid);
        $this->assertInstanceOf(Question::class, $fresh);
        $this->assertFalse($fresh->isDisabled());
    }

    public function testMoveQuestionUpAndDown(): void
    {
        $kernelBrowser = $this->getAdminClient();
        [$session, [$a, , $c]] = $this->createSessionWithQuestions(Session::STATUS_PENDING, ['A', 'B', 'C']);
        $sid = (int) $session->getId();
        $idA = (int) $a->getId();
        $idC = (int) $c->getId();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/move/up', $sid, $idC), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects('/admin/sessions/'.$sid.'#question-'.$idC);
        $this->assertSame(['A', 'C', 'B'], $this->questionTextsInOrder($sid));

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/move/down', $sid, $idA), ['_csrf_token' => self::CSRF]);
        $this->assertSame(['C', 'A', 'B'], $this->questionTextsInOrder($sid));

        // Aux bords, rien ne bouge.
        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/move/up', $sid, $idC), ['_csrf_token' => self::CSRF]);
        $this->assertSame(['C', 'A', 'B'], $this->questionTextsInOrder($sid));

        $kernelBrowser->request(Request::METHOD_GET, '/admin/sessions/'.$sid);
        $this->assertSelectorNotExists(\sprintf('#question-%s form[action$="/move/up"]', $idC));
        $this->assertSelectorExists(\sprintf('#question-%s form[action$="/move/down"]', $idC));
    }

    public function testQuestionActionsStayInTheQuestionsFrame(): void
    {
        $kernelBrowser = $this->getAdminClient();
        [$session, [$a]] = $this->createSessionWithQuestions(Session::STATUS_ACTIVE, ['A', 'B']);

        $crawler = $kernelBrowser->request(Request::METHOD_GET, '/admin/sessions/'.$session->getId());
        $frame = $crawler->filter('turbo-frame#questions-frame');
        $this->assertCount(1, $frame);

        // Monter, descendre, désactiver, activer, supprimer : la réponse ne remplace que la liste (pas de retour en haut).
        $card = $frame->filter('#question-'.$a->getId());
        foreach (['/move/down', '/toggle', '/activate', '/delete'] as $action) {
            $form = $card->filter(\sprintf('form[action$="%s"]', $action));
            $this->assertCount(1, $form, $action);
            $this->assertNull($form->attr('data-turbo-frame'), $action);
        }

        // La modification ouvre une autre page : elle sort du cadre.
        $this->assertSame('_top', $card->filter('a[href$="/edit"]')->attr('data-turbo-frame'));
    }

    public function testCannotMoveQuestionInClosedSession(): void
    {
        $kernelBrowser = $this->getAdminClient();
        [$session, [, $b]] = $this->createSessionWithQuestions(Session::STATUS_CLOSED, ['A', 'B']);
        $sid = (int) $session->getId();
        $idB = (int) $b->getId();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/questions/%s/move/up', $sid, $idB), ['_csrf_token' => self::CSRF]);
        $this->assertSame(['A', 'B'], $this->questionTextsInOrder($sid));
    }

    public function testNewQuestionGoesAfterLastOneEvenWithGaps(): void
    {
        $kernelBrowser = $this->getAdminClient();
        [$session, [$a]] = $this->createSessionWithQuestions(Session::STATUS_PENDING, ['A', 'B', 'C']);
        $sid = (int) $session->getId();
        // Supprimer « A » laisse B (1) et C (2) : compter les questions donnerait 2, comme C.
        $em = $this->em();
        $managedA = $em->find(Question::class, $a->getId());
        $this->assertInstanceOf(Question::class, $managedA);
        $em->remove($managedA);
        $em->flush();
        $this->em()->clear();

        $kernelBrowser->request(Request::METHOD_GET, \sprintf('/admin/sessions/%s/questions/new', $sid));
        $kernelBrowser->submitForm('Enregistrer', ['question[text]' => 'D']);

        $this->assertSame(['B', 'C', 'D'], $this->questionTextsInOrder($sid));
    }

    public function testParticipantsFrameEndpoint(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session frame');

        $em->persist($session);
        $em->flush();

        $id = $session->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_GET, \sprintf('/admin/sessions/%s/participants-frame', $id));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Aucun participant');
    }

    public function testParticipantCopyLinkButtonVisibleInFrame(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session lien participant');

        $em->persist($session);

        $participant = new Participant();
        $participant->setName('Luc Renard');
        $participant->setSession($session);

        $em->persist($participant);
        $em->flush();

        $id = $session->getId();
        $pToken = $participant->getToken();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_GET, \sprintf('/admin/sessions/%s/participants-frame', $id));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Luc Renard');

        $crawler = $kernelBrowser->getCrawler();
        $input = $crawler->filter('input[value*="/p/'.$pToken.'"]');
        $this->assertCount(1, $input);
    }

    public function testBulkAddParticipantsIgnoresDuplicatesAndBlankLines(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session ajout en masse');

        $existing = new Participant();
        $existing->setName('Alice Martin');
        $existing->setSession($session);

        $em->persist($session);
        $em->persist($existing);
        $em->flush();

        $id = $session->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/add-participant', $id), ['_csrf_token' => self::CSRF,
            'names' => "Alice Martin\n\n  Bob Durand  \nalice martin\nC\nClara Petit\r\n",
        ]);
        $this->assertResponseRedirects();
        $em->clear();

        $names = array_map(
            static fn (Participant $p): string => $p->getName(),
            $em->find(Session::class, $id)?->getParticipants()->toArray() ?? [],
        );
        sort($names);
        $this->assertSame(['Alice Martin', 'Bob Durand', 'Clara Petit'], $names);
    }

    public function testReleaseParticipantFreesTheName(): void
    {
        $kernelBrowser = $this->getAdminClient();
        $em = $this->em();

        $session = new Session();
        $session->setName('Session libération');

        $participant = new Participant();
        $participant->setName('Pris Par Erreur');
        $participant->setSession($session);
        $participant->claim();

        $em->persist($session);
        $em->persist($participant);
        $em->flush();

        $id = $session->getId();
        $pid = $participant->getId();
        $em->clear();

        $kernelBrowser->request(Request::METHOD_POST, \sprintf('/admin/sessions/%s/release-participant/%s', $id, $pid), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects();

        $fresh = $em->find(Participant::class, $pid);
        $this->assertInstanceOf(Participant::class, $fresh);
        $this->assertFalse($fresh->isClaimed());
    }
}
