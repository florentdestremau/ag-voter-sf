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

    private function assertPublished(string $topic, string $message = ''): void
    {
        $this->assertContains($topic, RecordingHub::topics(), $message ?: \sprintf('Rien n\'a été publié sur "%s". Publié : %s', $topic, implode(', ', array_unique(RecordingHub::topics()))));
    }

    private function assertNotPublished(string $topic): void
    {
        $this->assertNotContains($topic, RecordingHub::topics());
    }

    private function publishedBody(string $topic): string
    {
        $updates = RecordingHub::updatesFor($topic);
        $this->assertNotEmpty($updates, \sprintf('Rien n\'a été publié sur "%s".', $topic));

        return array_last($updates)?->getData() ?? '';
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

        $id = $fixture['session'];
        $this->assertPublished(\sprintf('session/%d/participants', $id));
        $this->assertPublished(\sprintf('session/%d/participant-events', $id));
        $frame = $this->publishedBody(\sprintf('session/%d/participants', $id));
        $this->assertStringContainsString('data-status="claimed"', $frame);
        $this->assertStringContainsString('data-testid="claimed-count">1<', $frame);
    }

    public function testAddingParticipantsPublishesTheFreshListIncludingNewNames(): void
    {
        $fixture = $this->createSession(names: ['Alice Martin']);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $fixture['session']), ['names' => "Bob Durand\nClara Petit"]);
        $this->assertResponseRedirects();

        $id = $fixture['session'];
        $frame = $this->publishedBody(\sprintf('session/%d/participants', $id));
        $this->assertStringContainsString('Bob Durand', $frame, 'Le HTML publié doit contenir les noms qui viennent d\'être ajoutés.');
        $this->assertStringContainsString('Clara Petit', $frame);
        $this->assertStringContainsString('data-testid="participants-count">3<', $frame);
        $this->assertPublished(\sprintf('session/%d/participant-events', $id), 'Les pages de choix du nom doivent être prévenues.');
    }

    public function testReleasingAParticipantPushesToAdminAndToThePersonConcerned(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/release-participant/%d', $fixture['session'], $fixture['participants']['Alice Martin']['id']));
        $this->assertResponseRedirects();

        $id = $fixture['session'];
        $this->assertPublished(\sprintf('session/%d/participants', $id));
        $this->assertPublished(\sprintf('session/%d/participant-events', $id));
        $this->assertStringContainsString('data-testid="claimed-count">0<', $this->publishedBody(\sprintf('session/%d/participants', $id)));
    }

    public function testRemovingAParticipantPushesToAdminAndToWatchers(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/remove-participant/%d', $fixture['session'], $fixture['participants']['Alice Martin']['id']));
        $this->assertResponseRedirects();

        $id = $fixture['session'];
        $frame = $this->publishedBody(\sprintf('session/%d/participants', $id));
        $this->assertStringNotContainsString('Alice Martin', $frame);
        $this->assertStringContainsString('data-testid="participants-count">1<', $frame);
        $this->assertPublished(\sprintf('session/%d/participant-events', $id));
    }

    public function testLeavingPushesToAdminAndToWatchers(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->client;

        $client->request(Request::METHOD_POST, \sprintf('/p/%s/leave', $fixture['participants']['Alice Martin']['token']));
        $this->assertResponseRedirects();

        $id = $fixture['session'];
        $this->assertStringContainsString('data-testid="claimed-count">0<', $this->publishedBody(\sprintf('session/%d/participants', $id)));
        $this->assertPublished(\sprintf('session/%d/participant-events', $id));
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
            $client->request(Request::METHOD_POST, $url);
            $this->assertResponseRedirects(null, null, $label);
            $this->assertPublished($topic, \sprintf('Les membres ne sont pas prévenus à l\'étape « %s ».', $label));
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

        $client->request(Request::METHOD_POST, \sprintf('/p/%s/submit-vote', $alice['token']), ['choice_id' => $question['pour']]);
        $this->assertResponseRedirects();

        $votes = $this->publishedBody(\sprintf('session/%d/votes', $fixture['session']));
        $this->assertStringContainsString('1/3', $votes);
        $this->assertStringContainsString('Pour', $votes);
        $this->assertPublished(\sprintf('participant/%d/events', $alice['id']), 'Les autres onglets du votant doivent être prévenus.');
        $this->assertNotPublished(\sprintf('participant/%d/events', $fixture['participants']['Bob Durand']['id']));
    }

    public function testAddingAParticipantDuringAQuestionUpdatesTheExpectedTotal(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE, ['Alice Martin'], ['Alice Martin']);
        $this->addQuestion($fixture['session'], Question::STATUS_ACTIVE);
        $client = $this->adminClient();

        $client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $fixture['session']), ['names' => 'Denis Roux']);

        $this->assertStringContainsString('0/2', $this->publishedBody(\sprintf('session/%d/votes', $fixture['session'])));
    }

    // -------------------------------------------------------------------------
    // Abonnements : les pages écoutent bien ce qui est publié
    // -------------------------------------------------------------------------

    public function testAdminPageListensToParticipantsAndVotes(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE);
        $this->addQuestion($fixture['session'], Question::STATUS_ACTIVE);
        $client = $this->adminClient();

        $client->request(Request::METHOD_GET, '/admin/sessions/'.$fixture['session']);
        $this->assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        $this->assertPageListensTo($html, \sprintf('session/%d/participants', $fixture['session']));
        $this->assertPageListensTo($html, \sprintf('session/%d/votes', $fixture['session']));
        $this->assertStringContainsString('id="participants-frame"', $html, 'La cible du turbo-stream "participants-frame" doit exister.');
        $this->assertStringContainsString('id="votes-frame-', $html, 'La cible du turbo-stream des votes doit exister.');
    }

    public function testMemberVotePageListensToSessionEventsAndToItsOwnEvents(): void
    {
        $fixture = $this->createSession(Session::STATUS_ACTIVE, claimed: ['Alice Martin']);
        $alice = $fixture['participants']['Alice Martin'];
        $client = $this->client;

        $client->request(Request::METHOD_GET, '/p/'.$alice['token']);
        $this->assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();

        $this->assertPageListensTo($html, \sprintf('session/%d/participant-events', $fixture['session']));
        $this->assertPageListensTo($html, \sprintf('participant/%d/events', $alice['id']));
        $this->assertStringContainsString('data-controller="mercure-reload"', $html);
        $this->assertStringContainsString('/p/'.$alice['token'].'/status', $html, 'Le frame doit se recharger depuis l\'endpoint de statut.');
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

        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $id), ['names' => 'Clara Petit']);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/open', $id));
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/questions/%d/activate', $id, $question['question']));

        $member = $this->client;
        $member->request(Request::METHOD_POST, '/s/'.$fixture['token'], ['participant' => $alice['id']]);
        $member->request(Request::METHOD_POST, \sprintf('/p/%s/submit-vote', $alice['token']), ['choice_id' => $question['pour']]);
        $admin->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/release-participant/%d', $id, $alice['id']));

        $pages = [];
        $admin->request(Request::METHOD_GET, '/admin/sessions/'.$id);
        $pages[] = (string) $admin->getResponse()->getContent();
        $member->request(Request::METHOD_GET, '/s/'.$fixture['token']);
        $pages[] = (string) $member->getResponse()->getContent();
        $member->request(Request::METHOD_GET, '/p/'.$alice['token']);
        $pages[] = (string) $member->getResponse()->getContent();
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
        $fixture = $this->createSession();
        $alice = $fixture['participants']['Alice Martin'];
        $client = $this->client;

        $client->request(Request::METHOD_GET, \sprintf('/p/%s/status', $alice['token']));

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="released"]');
        $this->assertSelectorTextContains('body', 'Votre nom a été libéré');
        $this->assertSelectorExists('a[data-turbo-frame="_top"][href="/s/'.$fixture['token'].'"]');
    }

    public function testStatusFrameTellsARemovedPersonTheyWereRemoved(): void
    {
        $client = $this->client;

        $client->request(Request::METHOD_GET, '/p/0123456789abcdef0123456789abcdef/status');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Vous avez été retiré de la session');
    }

    public function testClaimedPersonSeesTheNormalStatusFrame(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $client = $this->client;

        $client->request(Request::METHOD_GET, \sprintf('/p/%s/status', $fixture['participants']['Alice Martin']['token']));

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="released"]');
        $this->assertSelectorTextContains('body', 'Salle d\'attente');
    }

    public function testReleasedPersonReopeningTheirPersonalLinkIsSentBackToTheList(): void
    {
        $fixture = $this->createSession(claimed: ['Alice Martin']);
        $alice = $fixture['participants']['Alice Martin'];
        $client = $this->client;

        // Alice est reconnue sur cet appareil...
        $client->request(Request::METHOD_GET, '/p/'.$alice['token']);
        $this->assertResponseIsSuccessful();

        // ... l'admin libère son nom ...
        $em = $this->em();
        $entity = $em->find(Participant::class, $alice['id']);
        $this->assertInstanceOf(Participant::class, $entity);
        $entity->release();
        $em->flush();
        $em->clear();

        // ... elle ne reprend pas son nom automatiquement : retour à la liste.
        $client->request(Request::METHOD_GET, '/p/'.$alice['token']);
        $this->assertResponseRedirects('/s/'.$fixture['token']);
        $fresh = $em->find(Participant::class, $alice['id']);
        $this->assertInstanceOf(Participant::class, $fresh);
        $this->assertFalse($fresh->isClaimed());
    }

    public function testClosedSessionStatusFrameShowsTheEndScreen(): void
    {
        $fixture = $this->createSession(Session::STATUS_CLOSED, claimed: ['Alice Martin']);
        $client = $this->client;

        $client->request(Request::METHOD_GET, \sprintf('/p/%s/status', $fixture['participants']['Alice Martin']['token']));

        $this->assertSelectorTextContains('body', 'Session terminée');
    }
}
