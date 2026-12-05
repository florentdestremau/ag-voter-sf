<?php

namespace App\Tests\Functional;

use App\Entity\Choice;
use App\Entity\Participant;
use App\Entity\Question;
use App\Entity\Session;
use App\Tests\Support\RecordingHub;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Contrat « temps réel » : chaque action d'un parcours publie la bonne mise à jour Mercure
 * sur le bon sujet, et chaque page concernée est abonnée à ces sujets.
 *
 * Ces tests remplacent des tests de bout en bout (navigateur) : ils échouent si une action oublie de
 * publier, publie sur un autre sujet, ou si une page n'écoute plus le sujet publié.
 */
final class RealtimeContractTest extends WebTestCase
{
    /** Jeton CSRF sans état : seul compte ici le format (longueur) ; la protection vérifie l'en-tête Origin. */
    private const string CSRF = 'test-csrf-token-0123456789abcdef';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        RecordingHub::reset();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function adminClient(): KernelBrowser
    {
        $provider = self::getContainer()->get('security.user.provider.concrete.admin_provider');
        $this->assertInstanceOf(UserProviderInterface::class, $provider);
        $this->client->loginUser($provider->loadUserByIdentifier('admin'), 'admin');

        // Le navigateur envoie l'en-tête Origin ; c'est ce que contrôle la protection CSRF sans état.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        return $this->client;
    }

    /**
     * @param list<string> $names
     * @param list<string> $claimed noms déjà pris
     *
     * @return array{session: int, token: string, participants: array<string, array{id: int, token: string}>}
     */
    private function createSession(string $status = Session::STATUS_PENDING, array $names = ['Alice Martin', 'Bob Durand'], array $claimed = []): array
    {
        $em = $this->em();
        $session = new Session();
        $session->setName('Contrat temps réel');
        $session->setStatus($status);

        $em->persist($session);

        $participants = [];
        foreach ($names as $name) {
            $participant = new Participant();
            $participant->setName($name);
            $participant->setSession($session);
            if (\in_array($name, $claimed, true)) {
                $participant->claim();
            }

            $em->persist($participant);
            $participants[$name] = $participant;
        }

        $em->flush();
        $result = [
            'session' => (int) $session->getId(),
            'token' => $session->getToken(),
            'participants' => array_map(
                static fn (Participant $p): array => ['id' => (int) $p->getId(), 'token' => $p->getToken()],
                $participants,
            ),
        ];
        $em->clear();
        RecordingHub::reset();

        return $result;
    }

    /**
     * @return array{question: int, pour: int}
     */
    private function addQuestion(int $sessionId, string $status): array
    {
        $em = $this->em();
        $session = $em->find(Session::class, $sessionId);
        $this->assertInstanceOf(Session::class, $session);

        $question = new Question();
        $question->setSession($session);
        $question->setText('Approuvez-vous ?');
        $question->setStatus($status);

        $pour = new Choice()->setText('Pour')->setOrderIndex(0);
        $contre = new Choice()->setText('Contre')->setOrderIndex(1);
        $question->addChoice($pour);
        $question->addChoice($contre);

        $em->persist($question);
        $em->flush();

        $result = ['question' => (int) $question->getId(), 'pour' => (int) $pour->getId()];
        $em->clear();
        RecordingHub::reset();

        return $result;
    }

    /** Confirme le lien personnel sur l'appareil du client (« Oui, c'est moi »). */
    private function confirm(KernelBrowser $client, string $participantToken): void
    {
        $client->request(Request::METHOD_POST, '/p/'.$participantToken.'/confirm');
    }

    private function assertPublished(string $topic, string $message = ''): void
    {
        $this->assertContains($topic, RecordingHub::topics(), $message ?: \sprintf('Rien n\'a été publié sur "%s". Publié : %s', $topic, implode(', ', array_unique(RecordingHub::topics()))));
    }

    private function assertNotPublished(string $topic): void
    {
        $this->assertNotContains($topic, RecordingHub::topics());
    }

    /** @param array{token: string} $fixture */
    private function adminTopic(array $fixture): string
    {
        return \sprintf('session/%s/admin-events', $fixture['token']);
    }

    /** Contenu que la page admin recharge après le signal (route protégée par l'authentification admin). */
    private function adminParticipantsFrame(KernelBrowser $client, int $sessionId): string
    {
        $client->request(Request::METHOD_GET, \sprintf('/admin/sessions/%d/participants-frame', $sessionId));
        $this->assertResponseIsSuccessful();

        return (string) $client->getResponse()->getContent();
    }

    /** Un sujet est écouté soit via une URL de hub (mercure()), soit via turbo_stream_listen() (attribut topic-value). */
    private function listensTo(string $html, string $topic): bool
    {
        return str_contains($html, rawurlencode($topic)) || str_contains($html, 'topic-value="'.$topic.'"');
    }

    private function assertPageListensTo(string $html, string $topic): void
    {
        $this->assertTrue($this->listensTo($html, $topic), \sprintf('La page n\'écoute pas le sujet "%s".', $topic));
    }

    // -------------------------------------------------------------------------
    // Prise de nom, ajout, libération, retrait, départ -> admin et pages de choix
    // -------------------------------------------------------------------------

    public function testClaimingANamePushesToAdminAndToEveryoneWatching(): void
    {
        $fixture = $this->createSession();
        $client = $this->client;

        $client->request(Request::METHOD_POST, '/s/'.$fixture['token'], ['participant' => $fixture['participants']['Alice Martin']['id']]);
        $this->assertResponseRedirects();

        $this->assertPublished($this->adminTopic($fixture));
        $this->assertPublished(\sprintf('session/%d/participant-events', $fixture['session']));

        $frame = $this->adminParticipantsFrame($this->adminClient(), $fixture['session']);
        $this->assertStringContainsString('data-status="claimed"', $frame);
        $this->assertStringContainsString('data-testid="claimed-count">1<', $frame);
    }

    public function testAddingParticipantsPublishesAndTheReloadedListIncludesNewNames(): void
    {
        $fixture = $this->createSession(names: ['Alice Martin']);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $fixture['session']), ['_csrf_token' => self::CSRF, 'names' => "Bob Durand\nClara Petit"]);
        $this->assertResponseRedirects();

        $this->assertPublished($this->adminTopic($fixture));
        $this->assertPublished(\sprintf('session/%d/participant-events', $fixture['session']), 'Les pages de choix du nom doivent être prévenues.');

        $frame = $this->adminParticipantsFrame($client, $fixture['session']);
        $this->assertStringContainsString('Bob Durand', $frame);
        $this->assertStringContainsString('Clara Petit', $frame);
        $this->assertStringContainsString('data-testid="participants-count">3<', $frame);
    }

    public function testReleasingAParticipantPushesToAdminAndToThePersonConcerned(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/release-participant/%d', $fixture['session'], $fixture['participants']['Alice Martin']['id']), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects();

        $this->assertPublished($this->adminTopic($fixture));
        $this->assertPublished(\sprintf('session/%d/participant-events', $fixture['session']));
        $this->assertStringContainsString('data-testid="claimed-count">0<', $this->adminParticipantsFrame($client, $fixture['session']));
    }

    public function testRemovingAParticipantPushesToAdminAndToWatchers(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/remove-participant/%d', $fixture['session'], $fixture['participants']['Alice Martin']['id']), ['_csrf_token' => self::CSRF]);
        $this->assertResponseRedirects();

        $this->assertPublished($this->adminTopic($fixture));
        $this->assertPublished(\sprintf('session/%d/participant-events', $fixture['session']));
        $frame = $this->adminParticipantsFrame($client, $fixture['session']);
        $this->assertStringNotContainsString('Alice Martin', $frame);
        $this->assertStringContainsString('data-testid="participants-count">1<', $frame);
    }

    public function testLeavingPushesToAdminAndToWatchers(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->client;
        $this->confirm($client, $fixture['participants']['Alice Martin']['token']);
        RecordingHub::reset();

        $client->request(Request::METHOD_POST, \sprintf('/p/%s/leave', $fixture['participants']['Alice Martin']['token']));
        $this->assertResponseRedirects();

        $this->assertPublished($this->adminTopic($fixture));
        $this->assertPublished(\sprintf('session/%d/participant-events', $fixture['session']));
        $this->assertStringContainsString('data-testid="claimed-count">0<', $this->adminParticipantsFrame($this->adminClient(), $fixture['session']));
    }

    // -------------------------------------------------------------------------
    // Cycle de vie de la session et des questions -> pages des membres
    // -------------------------------------------------------------------------

    public function testSessionAndQuestionLifecycleNotifiesMembersAtEveryStep(): void
    {
        $fixture = $this->createSession();
        $question = $this->addQuestion($fixture['session'], Question::STATUS_PENDING);
        $client = $this->adminClient();
        $topic = \sprintf('session/%d/participant-events', $fixture['session']);

        $steps = [
            'ouverture de la session' => \sprintf('/admin/sessions/%d/open', $fixture['session']),
            'activation de la question' => \sprintf('/admin/sessions/%d/questions/%d/activate', $fixture['session'], $question['question']),
            'fermeture de la question' => \sprintf('/admin/sessions/%d/questions/%d/close', $fixture['session'], $question['question']),
            'fermeture de la session' => \sprintf('/admin/sessions/%d/close', $fixture['session']),
        ];

        foreach ($steps as $label => $url) {
            RecordingHub::reset();
            $client->request(Request::METHOD_POST, $url, ['_csrf_token' => self::CSRF]);
            $this->assertResponseRedirects(null, null, $label);
            $this->assertPublished($topic, \sprintf("Les membres ne sont pas prévenus à l'étape « %s ».", $label));
        }
    }

    // -------------------------------------------------------------------------
    // Votes -> admin et autres onglets du votant
    // -------------------------------------------------------------------------

    public function testVotePushesLiveCountsToAdminAndRefreshesTheVotersOtherTabs(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE, ['Alice Martin', 'Bob Durand', 'Clara Petit'], ['Alice Martin', 'Bob Durand', 'Clara Petit']);
        $question = $this->addQuestion($fixture['session'], Question::STATUS_ACTIVE);
        $alice = $fixture['participants']['Alice Martin'];
        $client = $this->client;
        $this->confirm($client, $alice['token']);
        RecordingHub::reset();

        $client->request(Request::METHOD_POST, \sprintf('/p/%s/submit-vote', $alice['token']), ['choice_id' => $question['pour']]);
        $this->assertResponseRedirects();

        $this->assertPublished($this->adminTopic($fixture));
        $this->assertPublished(\sprintf('participant/%d/events', $alice['id']), 'Les autres onglets du votant doivent être prévenus.');
        $this->assertNotPublished(\sprintf('participant/%d/events', $fixture['participants']['Bob Durand']['id']));

        $admin = $this->adminClient();
        $admin->request(Request::METHOD_GET, \sprintf('/admin/sessions/%d/questions/%d/votes-frame', $fixture['session'], $question['question']));
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', '1/3');
        $this->assertSelectorTextContains('body', 'Pour');
    }

    public function testAddingAParticipantDuringAQuestionUpdatesTheExpectedTotal(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE, ['Alice Martin'], ['Alice Martin']);
        $question = $this->addQuestion($fixture['session'], Question::STATUS_ACTIVE);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $fixture['session']), ['_csrf_token' => self::CSRF, 'names' => 'Denis Roux']);

        $this->assertPublished($this->adminTopic($fixture));
        $client->request(Request::METHOD_GET, \sprintf('/admin/sessions/%d/questions/%d/votes-frame', $fixture['session'], $question['question']));
        $this->assertSelectorTextContains('body', '0/2');
    }

    // -------------------------------------------------------------------------
    // Abonnements : les pages écoutent bien ce qui est publié
    // -------------------------------------------------------------------------

    public function testAdminPageListensToTheAdminTopicOnParticipantsAndVotes(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE);
        $question = $this->addQuestion($fixture['session'], Question::STATUS_ACTIVE);
        $client = $this->adminClient();

        $client->request(Request::METHOD_GET, '/admin/sessions/'.$fixture['session']);
        $this->assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        $this->assertPageListensTo($html, $this->adminTopic($fixture));
        $this->assertSelectorExists(\sprintf('turbo-frame#participants-frame[data-controller="mercure-reload"][src="/admin/sessions/%d/participants-frame"]', $fixture['session']));
        $this->assertSelectorExists(\sprintf('turbo-frame#votes-frame-%d[data-controller="mercure-reload"]', $question['question']));
    }

    /**
     * Le hub Mercure est lisible anonymement : rien d'autre qu'un signal ne doit y transiter
     * (ni noms, ni liens personnels /p/{token}, ni décomptes de votes, ni HTML).
     */
    public function testNothingButReloadSignalsIsEverPublished(): void
    {
        $fixture = $this->createSession(Session::STATUS_PENDING, ['Alice Martin', 'Bob Durand']);
        $question = $this->addQuestion($fixture['session'], Question::STATUS_PENDING);
        $admin = $this->adminClient();
        $alice = $fixture['participants']['Alice Martin'];
        $id = $fixture['session'];

        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $id), ['_csrf_token' => self::CSRF, 'names' => 'Clara Petit']);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/open', $id), ['_csrf_token' => self::CSRF]);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/questions/%d/activate', $id, $question['question']), ['_csrf_token' => self::CSRF]);
        $admin->request(Request::METHOD_POST, '/s/'.$fixture['token'], ['participant' => $alice['id']]);
        $admin->request(Request::METHOD_POST, \sprintf('/p/%s/submit-vote', $alice['token']), ['choice_id' => $question['pour']]);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/release-participant/%d', $id, $alice['id']), ['_csrf_token' => self::CSRF]);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/remove-participant/%d', $id, $fixture['participants']['Bob Durand']['id']), ['_csrf_token' => self::CSRF]);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/questions/%d/close', $id, $question['question']), ['_csrf_token' => self::CSRF]);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/close', $id), ['_csrf_token' => self::CSRF]);

        $updates = RecordingHub::updates();
        $this->assertNotEmpty($updates);
        foreach ($updates as $update) {
            $this->assertSame('{"type":"reload"}', $update->getData(), \sprintf('Le sujet "%s" transporte autre chose qu\'un signal.', implode(',', $update->getTopics())));
        }

        // Le sujet admin n'est pas devinable à partir des ids séquentiels : il repose sur le token de session.
        $this->assertContains($this->adminTopic($fixture), RecordingHub::topics());
        $this->assertNotContains(\sprintf('session/%d/participants', $id), RecordingHub::topics());
        $this->assertNotContains(\sprintf('session/%d/votes', $id), RecordingHub::topics());
    }

    public function testMemberVotePageListensToSessionEventsAndToItsOwnEvents(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE, claimed: ['Alice Martin']);
        $alice = $fixture['participants']['Alice Martin'];
        $client = $this->client;
        $this->confirm($client, $alice['token']);

        $client->request(Request::METHOD_GET, '/p/'.$alice['token']);
        $this->assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        $this->assertPageListensTo($html, \sprintf('session/%d/participant-events', $fixture['session']));
        $this->assertPageListensTo($html, \sprintf('participant/%d/events', $alice['id']));
        $this->assertStringContainsString('data-controller="mercure-reload"', $html);
        $this->assertStringContainsString('/p/'.$alice['token'].'/status', $html, "Le frame doit se recharger depuis l'endpoint de statut.");
    }

    public function testNamePickerPageListensAndExposesAReloadableList(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->client;

        $client->request(Request::METHOD_GET, '/s/'.$fixture['token']);
        $this->assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        $this->assertPageListensTo($html, \sprintf('session/%d/participant-events', $fixture['session']));
        $this->assertStringContainsString('/s/'.$fixture['token'].'/list', $html);

        $client->request(Request::METHOD_GET, '/s/'.$fixture['token'].'/list');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('li[data-participant="Alice Martin"][data-claimed="true"]');
        $this->assertSelectorExists('li[data-participant="Bob Durand"][data-claimed="false"] button');
    }

    /**
     * Garde-fou global : tout sujet publié pendant un parcours complet est écouté par au moins une page.
     */
    public function testEveryPublishedTopicIsListenedToBySomePage(): void
    {
        $fixture = $this->createSession(Session::STATUS_PENDING, ['Alice Martin', 'Bob Durand']);
        $question = $this->addQuestion($fixture['session'], Question::STATUS_PENDING);
        $admin = $this->adminClient();
        $alice = $fixture['participants']['Alice Martin'];
        $id = $fixture['session'];

        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $id), ['_csrf_token' => self::CSRF, 'names' => 'Clara Petit']);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/open', $id), ['_csrf_token' => self::CSRF]);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/questions/%d/activate', $id, $question['question']), ['_csrf_token' => self::CSRF]);

        $member = $this->client;
        $member->request(Request::METHOD_POST, '/s/'.$fixture['token'], ['participant' => $alice['id']]);
        $member->request(Request::METHOD_POST, \sprintf('/p/%s/submit-vote', $alice['token']), ['choice_id' => $question['pour']]);

        $pages = [];
        $admin->request(Request::METHOD_GET, '/admin/sessions/'.$id);
        $pages[] = (string) $admin->getResponse()->getContent();
        $member->request(Request::METHOD_GET, '/p/'.$alice['token']);
        $pages[] = (string) $member->getResponse()->getContent();
        $member->request(Request::METHOD_GET, '/s/'.$fixture['token'].'/list');
        $member->request(Request::METHOD_GET, '/s/'.$fixture['token']);
        $pages[] = (string) $member->getResponse()->getContent();
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/release-participant/%d', $id, $alice['id']), ['_csrf_token' => self::CSRF]);
        $all = implode("\n", $pages);

        $topics = array_unique(RecordingHub::topics());
        $this->assertNotEmpty($topics);
        foreach ($topics as $topic) {
            $this->assertTrue($this->listensTo($all, $topic), \sprintf('Le sujet publié "%s" n\'est écouté par aucune page.', $topic));
        }
    }

    // -------------------------------------------------------------------------
    // Ce que voit une personne dont la situation change pendant qu'elle est connectée
    // -------------------------------------------------------------------------

    public function testStatusFrameTellsAReleasedPersonToChooseAgain(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $alice = $fixture['participants']['Alice Martin'];
        $client = $this->client;
        $this->confirm($client, $alice['token']);

        // L'admin libère le nom : l'ancien lien est révoqué (token changé).
        $admin = $this->adminClient();
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/release-participant/%d', $fixture['session'], $alice['id']), ['_csrf_token' => self::CSRF]);

        // Le même appareil, qui garde l'ancien token, est renvoyé vers la liste.
        $client->request(Request::METHOD_GET, \sprintf('/p/%s/status', $alice['token']));

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="released"]');
        $this->assertSelectorTextContains('body', "Vous n'êtes plus connecté");
        $this->assertSelectorExists('a[data-turbo-frame="_top"][href="/s/'.$fixture['token'].'"]');
    }

    public function testStatusFrameForAnUnknownLinkTellsToReopenTheShareLink(): void
    {
        $client = $this->client;

        $client->request(Request::METHOD_GET, '/p/0123456789abcdef0123456789abcdef/status');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', "Vous n'êtes plus connecté");
        $this->assertSelectorNotExists('a[href^="/s/"]');
    }

    public function testConfirmedPersonSeesTheNormalStatusFrame(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $token = $fixture['participants']['Alice Martin']['token'];
        $client = $this->client;
        $this->confirm($client, $token);

        $client->request(Request::METHOD_GET, \sprintf('/p/%s/status', $token));

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="released"]');
        $this->assertSelectorTextContains('body', "Salle d'attente");
    }

    public function testAReleasedLinkIsDeadEverywhere(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE, claimed: ['Alice Martin']);
        $question = $this->addQuestion($fixture['session'], Question::STATUS_ACTIVE);
        $alice = $fixture['participants']['Alice Martin'];
        $client = $this->client;
        $this->confirm($client, $alice['token']);

        $admin = $this->adminClient();
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/release-participant/%d', $fixture['session'], $alice['id']), ['_csrf_token' => self::CSRF]);

        // L'ancien lien ne permet plus ni de voir, ni de voter, ni de libérer, ni de reprendre le nom.
        $client->request(Request::METHOD_GET, '/p/'.$alice['token']);
        $this->assertResponseStatusCodeSame(404);
        $client->request(Request::METHOD_POST, \sprintf('/p/%s/submit-vote', $alice['token']), ['choice_id' => $question['pour']]);
        $this->assertResponseStatusCodeSame(404);
        $client->request(Request::METHOD_POST, \sprintf('/p/%s/confirm', $alice['token']));
        $this->assertResponseStatusCodeSame(404);
        $client->request(Request::METHOD_POST, \sprintf('/p/%s/leave', $alice['token']));
        $this->assertResponseRedirects('/');

        $fresh = $this->em()->find(Participant::class, $alice['id']);
        $this->assertInstanceOf(Participant::class, $fresh);
        $this->assertFalse($fresh->isClaimed());
        $this->assertNotSame($alice['token'], $fresh->getToken());
        $this->assertCount(0, $fresh->getVotes());
    }

    public function testClosedSessionStatusFrameShowsTheEndScreen(): void
    {
        $fixture = $this->createSession(Session::STATUS_CLOSED, claimed: ['Alice Martin']);
        $token = $fixture['participants']['Alice Martin']['token'];
        $client = $this->client;
        $this->confirm($client, $token);

        $client->request(Request::METHOD_GET, \sprintf('/p/%s/status', $token));

        $this->assertSelectorTextContains('body', 'Session terminée');
    }
}
