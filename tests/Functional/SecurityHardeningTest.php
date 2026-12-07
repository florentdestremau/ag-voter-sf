<?php

namespace App\Tests\Functional;

use App\Entity\Participant;
use App\Entity\Session;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * Garde-fous issus de l'audit de sécurité : chaque test correspond à une faille constatée puis corrigée.
 */
final class SecurityHardeningTest extends WebTestCase
{
    private const string TOKEN = 'test-csrf-token-0123456789abcdef';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    private function em(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function loginAsAdmin(): void
    {
        $provider = self::getContainer()->get('security.user.provider.concrete.admin_provider');
        $this->assertInstanceOf(UserProviderInterface::class, $provider);
        $this->client->loginUser($provider->loadUserByIdentifier('admin'), 'admin');
    }

    /** @return array{id: int, token: string, pid: int} */
    private function createSession(): array
    {
        $em = $this->em();
        $session = new Session();
        $session->setName('Durcissement');

        $participant = new Participant();
        $participant->setName('Alice <b>Martin</b>');
        $participant->setSession($session);

        $em->persist($session);
        $em->persist($participant);
        $em->flush();

        $result = ['id' => (int) $session->getId(), 'token' => $session->getToken(), 'pid' => (int) $participant->getId()];
        $em->clear();

        return $result;
    }

    // -------------------------------------------------------------------------
    // CSRF sur les actions admin
    // -------------------------------------------------------------------------

    public function testAdminActionFromAForeignOriginIsRejected(): void
    {
        $fixture = $this->createSession();
        $this->loginAsAdmin();

        $this->client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/open', $fixture['id']), ['_csrf_token' => self::TOKEN], [], ['HTTP_ORIGIN' => 'https://evil.example']);

        $this->assertResponseStatusCodeSame(403);
        $session = $this->em()->find(Session::class, $fixture['id']);
        $this->assertInstanceOf(Session::class, $session);
        $this->assertTrue($session->isPending(), 'La session ne doit pas avoir été ouverte.');
    }

    public function testAdminActionWithoutTokenIsRejected(): void
    {
        $fixture = $this->createSession();
        $this->loginAsAdmin();

        $this->client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/add-participant', $fixture['id']), ['names' => 'Intrus'], [], ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminActionFromTheSameOriginWithATokenIsAccepted(): void
    {
        $fixture = $this->createSession();
        $this->loginAsAdmin();

        $this->client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/open', $fixture['id']), ['_csrf_token' => self::TOKEN], [], ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseRedirects();
    }

    public function testEveryAdminFormCarriesACsrfToken(): void
    {
        $fixture = $this->createSession();
        $this->loginAsAdmin();

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/sessions/'.$fixture['id']);
        $this->assertResponseIsSuccessful();

        $forms = $crawler->filter('main form[method="post"]');
        $this->assertGreaterThan(0, $forms->count());
        $forms->each(function ($form): void {
            $this->assertCount(1, $form->filter('input[name="_csrf_token"]'), 'Un formulaire admin sans jeton CSRF : '.$form->attr('action'));
        });
    }

    /**
     * Dès qu'un formulaire Symfony (édition de question…) a été validé par double-submit, Symfony l'exige pour
     * toute la session : chaque champ CSRF doit donc charger le contrôleur JS qui génère le jeton et son cookie.
     */
    public function testEveryCsrfFieldLoadsTheDoubleSubmitController(): void
    {
        $fixture = $this->createSession();

        $crawler = $this->client->request(Request::METHOD_GET, '/login');
        $this->assertCount(1, $crawler->filter('input[name="_csrf_token"][data-controller="csrf-protection"]'), 'Formulaire de connexion');

        $this->loginAsAdmin();
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/sessions/'.$fixture['id']);
        $this->assertResponseIsSuccessful();

        $fields = $crawler->filter('input[name="_csrf_token"]');
        $this->assertGreaterThan(0, $fields->count());
        $fields->each(function ($field): void {
            $this->assertSame('csrf-protection', $field->attr('data-controller'), 'Champ CSRF sans double-submit : '.$field->closest('form')?->attr('action'));
        });
    }

    public function testAdminActionStillAcceptedAfterADoubleSubmittedForm(): void
    {
        $fixture = $this->createSession();
        $this->loginAsAdmin();
        $headers = ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];

        // Ce que fait le contrôleur JS : un jeton aléatoire, dans le champ et dans un cookie nommé d'après lui.
        $doubleSubmit = function (string $uri, array $parameters, string $field) use ($headers): void {
            $token = bin2hex(random_bytes(16));
            $this->client->getCookieJar()->set(new Cookie('csrf-token_'.$token, 'csrf-token'));
            $this->client->request(Request::METHOD_POST, $uri, [...$parameters, $field => $token], [], $headers);
        };

        $doubleSubmit(\sprintf('/admin/sessions/%d/add-participant', $fixture['id']), ['names' => 'Bob'], '_csrf_token');
        $this->assertResponseRedirects();

        $doubleSubmit(\sprintf('/admin/sessions/%d/open', $fixture['id']), [], '_csrf_token');
        $this->assertResponseRedirects();

        // Sans double-submit, la même session refuse désormais l'action : c'était le bug vu en production.
        $this->client->request(Request::METHOD_POST, \sprintf('/admin/sessions/%d/close', $fixture['id']), ['_csrf_token' => 'csrf-token'], [], $headers);
        $this->assertResponseStatusCodeSame(403);
    }

    // -------------------------------------------------------------------------
    // Connexion : CSRF et limitation des tentatives
    // -------------------------------------------------------------------------

    public function testLoginWithoutCsrfTokenIsRejected(): void
    {
        $this->client->request(Request::METHOD_POST, '/login', ['username' => 'admin', 'password' => 'whatever'], [], ['HTTP_ORIGIN' => 'http://localhost']);

        $this->assertResponseRedirects('/login');
        $this->client->followRedirect();
        $this->assertSelectorExists('.alert-danger');
    }

    public function testRepeatedFailedLoginsAreThrottled(): void
    {
        $messages = [];
        for ($i = 0; $i < 7; ++$i) {
            $this->client->request(Request::METHOD_POST, '/login', ['username' => 'admin', 'password' => 'wrong-'.$i, '_csrf_token' => self::TOKEN], [], ['HTTP_ORIGIN' => 'http://localhost', 'REMOTE_ADDR' => '203.0.113.9']);
            $this->client->followRedirect();
            $messages[] = trim($this->client->getCrawler()->filter('.alert-danger')->text());
        }

        $last = end($messages);
        $this->assertNotSame($messages[0], $last, 'Après plusieurs échecs, le message doit changer (blocage temporaire).');
        $this->assertMatchesRegularExpression('/Trop de tentatives|Too many/i', $last);
    }

    // -------------------------------------------------------------------------
    // En-têtes X-Forwarded-* forgés par un client
    // -------------------------------------------------------------------------

    public function testForgedForwardedHostAndPrefixDoNotChangeGeneratedUrls(): void
    {
        $fixture = $this->createSession();

        $this->client->request(Request::METHOD_GET, '/s/'.$fixture['token'], [], [], [
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
            'HTTP_X_FORWARDED_PREFIX' => '/evil',
            'HTTP_X_FORWARDED_PORT' => '4444',
        ]);
        $this->assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringNotContainsString('/evil', $html);
        $this->assertStringNotContainsString(':4444', $html);
    }

    // -------------------------------------------------------------------------
    // Échappement des noms dans le JavaScript en ligne
    // -------------------------------------------------------------------------

    public function testParticipantNamesAreEscapedInInlineJavascriptAndHtml(): void
    {
        $em = $this->em();
        $fixture = $this->createSession();
        $session = $em->find(Session::class, $fixture['id']);
        $this->assertInstanceOf(Session::class, $session);
        $evil = new Participant();
        $evil->setName("x');alert(1);//");
        $evil->setSession($session);
        $evil->claim();

        $em->persist($evil);
        $em->flush();
        $em->clear();
        $this->loginAsAdmin();

        $this->client->request(Request::METHOD_GET, \sprintf('/admin/sessions/%d/participants-frame', $fixture['id']));
        $html = (string) $this->client->getResponse()->getContent();

        $this->assertStringNotContainsString("confirm('Retirer x');alert(1)", $html);
        $this->assertStringNotContainsString("confirm('Retirer x&#039;);alert(1)", $html);
        $this->assertStringNotContainsString('<b>Martin</b>', $html, 'Le nom doit être échappé en HTML.');
        $this->assertStringContainsString('&lt;b&gt;Martin&lt;/b&gt;', $html);
        $this->assertStringNotContainsString("writeText('", $html, 'Le lien personnel ne doit plus être injecté dans du JavaScript.');
    }

    // -------------------------------------------------------------------------
    // Configuration Caddy : en-têtes de sécurité (vérifiés dans les deux Caddyfile)
    // -------------------------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function caddyfiles(): iterable
    {
        yield 'image Docker' => [\dirname(__DIR__, 2).'/frankenphp/Caddyfile'];
        yield 'binaire embarqué' => [\dirname(__DIR__, 2).'/frankenphp/Caddyfile.embed'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('caddyfiles')]
    public function testCaddyfileSetsSecurityHeaders(string $path): void
    {
        $content = (string) file_get_contents($path);

        foreach (['X-Frame-Options DENY', 'X-Content-Type-Options nosniff', 'Referrer-Policy no-referrer', 'Strict-Transport-Security', "frame-ancestors 'none'", "form-action 'self'"] as $expected) {
            $this->assertStringContainsString($expected, $content, \sprintf('%s manque dans %s', $expected, basename($path)));
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('caddyfiles')]
    public function testCaddyfileKeepsMercureInCompatibilityModeAndAdminOff(string $path): void
    {
        $content = (string) file_get_contents($path);

        $this->assertStringContainsString('protocol_version_compatibility 8', $content);
        $this->assertStringContainsString('admin off', $content);
    }

    // -------------------------------------------------------------------------
    // Pas de secret par défaut dans .env (chargé en production si l'environnement ne le surcharge pas)
    // -------------------------------------------------------------------------

    public function testDotEnvShipsNoSecretDefaults(): void
    {
        $values = new \Symfony\Component\Dotenv\Dotenv()->parse((string) file_get_contents(\dirname(__DIR__, 2).'/.env'));

        foreach (['ADMIN_PASSWORD_HASH', 'APP_SECRET', 'MERCURE_JWT_SECRET'] as $name) {
            $this->assertArrayHasKey($name, $values, $name.' doit rester documenté dans .env');
            $this->assertSame('', $values[$name], $name." ne doit pas avoir de valeur par défaut dans .env (production : variable d'environnement)");
        }
    }
}
