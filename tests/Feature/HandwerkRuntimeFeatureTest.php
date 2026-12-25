<?php

declare(strict_types=1);

// grenze-pruefen: erlaubt AppContext, ErrorHandler (app-844.5.58)

use App\Cli\CliContext;
use App\Cli\Command\BuildCommand;
use App\Cli\Command\TokenCommand;
use Gaksash\Runtime\AppContext;
use Gaksash\Runtime\ConfigCompiled;
use Gaksash\Runtime\Contact\ContactForm;
use Gaksash\Runtime\Contact\ContactMessages;
use Gaksash\Runtime\ErrorHandler;
use Gaksash\Runtime\Lang\ErrorTexts;
use Gaksash\Runtime\View\HtmlRuntimePageView;
use App\Testing\FeatureTestCase;
use App\Testing\TemplateDeps;
use PHPUnit\Framework\Attributes\DataProvider;
use PipelineConfigSpec\PipelineConfig;
use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Handwerk-Vorlage mit der echten Runtime: Kopie von vorlage
 * im Test-Root (node_modules als Symlink auf die Installation im Repo),
 * echter Astro-Build über BuildCommand mit der Pipeline dev, einmal je
 * Klasse. Die Runtime startet ohne templates/ und ohne Twig und bedient
 * Kontakt (HTML-Modus), Sprachauswahl, 429, 404 und die Fehlerseite
 * ohne erkannte Sprache (404, 500) aus den Astro-Artefakten.
 * MAIL_STDOUT der Pipeline dev ersetzt den Versand. Das Angebot
 * (/angebot) ist eine Token-Seite: Token stellt der Befehl token der CLI
 * aus; ohne Token liefert die Runtime die öffentliche Seite, mit
 * ungültigem Token 403 mit der Fehlerseite der Vorlage. Das Modul
 * Angebot annehmen (POST /angebot/annehmen) prüft ein SMTP-Empfänger im
 * Test (tests/Support/smtp-sink.php), weil MAIL_STDOUT unter PHPUnit
 * nichts ausgibt.
 */
final class HandwerkRuntimeFeatureTest extends FeatureTestCase
{
    private const HANDWERK = 'vorlage';
    private const SKIPPED = ['node_modules', '.astro', 'dist', 'tests'];
    private const SETUP_HINT = 'einmal vorab: vendor/bin/cli setup dev'
        . ' (npm ci in vorlage)';
    private const LANGS = ['de', 'en'];
    private const FIELDS = 'name email telefon message';
    private const OFFER = 'demo-kundin';
    private const ACCEPT_PATH = '/angebot/annehmen';
    private const SINK = __DIR__ . '/../Support/smtp-sink.php';

    /** @var resource|null Prozess des SMTP-Empfängers */
    private $sink = null;
    private string $mailDir = '';

    /** Ordner mit var/cache/html und public/ des Builds der Klasse. */
    private static ?string $snapshot = null;

    protected function templatePath(): string
    {
        return self::HANDWERK;
    }

    protected function templateSource(): string
    {
        return VORLAGE_ROOT;
    }

    /** Kopie ohne Build-Reste; node_modules als Symlink. */
    protected function installTemplate(): void
    {
        $modules = $this->projectTemplateRoot() . '/node_modules';
        TemplateDeps::require(
            $modules,
            self::HANDWERK . '/node_modules',
            self::SETUP_HINT
        );
        $this->copyHandwerk($modules);
        // Die Pipeline-Dateien des Projekts ersetzen die des Pakets.
        $this->copyDir(
            PROJEKT_ROOT . '/' . self::PIPELINE_DIR,
            $this->root . '/' . self::PIPELINE_DIR
        );
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->configure([
            'TEMPLATE_PATH' => self::HANDWERK,
            'CONTENT_PATH' => self::HANDWERK . '/fixtures',
            'CONTENT_LANGS' => '"de,en"',
            'APP_LOG_CHANNEL' => 'file',
        ]);
        if (self::$snapshot === null) {
            $this->clearHtml();
            $this->buildSite();
            self::$snapshot = $this->saveSnapshot();
            return;
        }
        $this->restoreSnapshot(self::$snapshot);
    }

    protected function tearDown(): void
    {
        $this->stopSink();
        // removeDir folgt Symlinks: node_modules der Vorlage im Repo
        // darf nicht mitgelöscht werden.
        if (isset($this->root)) {
            self::unlinkSymlinks($this->root);
        }
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$snapshot !== null) {
            self::removeTree(dirname(self::$snapshot));
            self::$snapshot = null;
        }
    }

    public function testRuntimeStartsWithoutTemplatesAndTwig(): void
    {
        self::assertDirectoryDoesNotExist(
            $this->handwerkRoot() . '/templates'
        );

        $context = AppContext::fromConfig(
            new ConfigCompiled($this->root),
            $this->root,
            dirname($this->root),
            ''
        );

        self::assertNull($context->twig);
        self::assertInstanceOf(
            HtmlRuntimePageView::class,
            $context->pageView
        );
        $response = $this->get('/?lang=de');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html('home/de/index.html'),
            (string) $response->getBody()
        );
    }

    public function testGetShowsAstroFormWithCaptchaAndFields(): void
    {
        $response = $this->get('/kontakt?lang=de');

        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Kontakt', 'de');
        $form = '//form[@data-contact-form]';
        self::assertSame(
            '/kontakt',
            $this->attr($xpath, $form, 'action')
        );
        self::assertSame(
            self::FIELDS,
            $this->attr($xpath, $form, 'data-contact-fields')
        );
        $captchaId = $this->inputValue($xpath, 'captcha_id');
        self::assertNotSame('', $captchaId);
        self::assertNotNull(
            $this->buildCaptchaService()->getChallenge($captchaId)
        );
        self::assertSame(
            '/captcha.png?id=' . $captchaId,
            $this->attr($xpath, '//img[@data-contact-captcha]', 'src')
        );
        $error = $this->element($xpath, '//*[@data-contact-error]');
        self::assertTrue($error->hasAttribute('hidden'));
        self::assertSame(
            '1',
            (string) $xpath->evaluate(
                'count(//script[@src="/js/contact-keep.js"][@defer])'
            )
        );
    }

    public function testValidPostShowsAstroConfirmationMasked(): void
    {
        $ip = '203.0.113.70';
        $challenge = $this->challengeFor($ip);
        $values = [
            'name' => 'Erika & <Co>',
            'email' => 'erika@example.com',
            'telefon' => '0221 "123"',
            'message' => 'Absatz <b>lösen</b>, bitte',
        ];

        $response = $this->post($ip, 'de', $values + [
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => $challenge['solution_text'],
        ]);

        self::assertSame(200, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Vielen Dank', 'de');
        foreach ($values as $name => $value) {
            $query = "//*[@data-contact-sent=\"{$name}\"]";
            self::assertSame($value, $this->text($xpath, $query));
        }
        $body = (string) $response->getBody();
        self::assertStringNotContainsString('<Co>', $body);
        self::assertStringNotContainsString('<b>lösen</b>', $body);
    }

    public function testInvalidPostShowsAstroFormWithValues(): void
    {
        $ip = '203.0.113.71';
        $challenge = $this->challengeFor($ip);

        $response = $this->post($ip, 'en', [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'telefon' => '0221 123',
            'message' => 'Hello',
            'captcha_id' => $challenge['captcha_id'],
            'captcha_answer' => 'wrong',
        ]);

        self::assertSame(400, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Contact', 'en');
        $expected = [
            'name' => 'Max Mustermann',
            'email' => 'max@example.com',
            'telefon' => '0221 123',
        ];
        foreach ($expected as $name => $value) {
            self::assertSame($value, $this->inputValue($xpath, $name));
        }
        self::assertSame(
            'Hello',
            $this->text($xpath, '//textarea[@name="message"]')
        );
        $error = $this->element($xpath, '//*[@data-contact-error]');
        self::assertSame(
            $this->messages()->text('invalid', 'en'),
            trim($error->textContent)
        );
        self::assertFalse($error->hasAttribute('hidden'));
    }

    public function testRateLimitAnswersWithAstroErrorPage(): void
    {
        $app = $this->app();
        $server = ['REMOTE_ADDR' => '203.0.113.72'];
        for ($i = 1; $i <= 6; $i++) {
            $response = $app->handle(
                (new ServerRequestFactory())
                    ->createServerRequest(
                        'POST',
                        '/kontakt?lang=en',
                        $server
                    )
                    ->withParsedBody([])
            );
        }

        self::assertSame(429, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Error', 'en');
        $messages = $this->messages();
        self::assertSame(
            $messages->text('rate_limited_title', 'en'),
            $this->text($xpath, '//*[@data-error-title]')
        );
        self::assertSame(
            $messages->text('rate_limited_text', 'en'),
            $this->text($xpath, '//*[@data-error-message]')
        );
    }

    public function testWithoutLangAnswersWithAstroLangSelect(): void
    {
        $response = $this->get('/');

        self::assertSame(300, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $html = $xpath->query('//html')->item(0);
        self::assertInstanceOf(DOMElement::class, $html);
        self::assertSame('mul', $html->getAttribute('lang'));
        self::assertSame(
            'Sprache wählen · Choose a language | Sohle und Naht Demo',
            $this->text($xpath, '//title')
        );
        self::assertSame(0, $xpath->query('//nav')->length);
        $names = ['de' => 'Deutsch', 'en' => 'English'];
        foreach ($names as $lang => $name) {
            $link = "//a[@data-lang-select=\"{$lang}\"]";
            self::assertSame($name, $this->text($xpath, $link));
            self::assertSame(
                "?lang={$lang}",
                $this->attr($xpath, $link, 'href')
            );
        }
    }

    #[DataProvider('langs')]
    public function testUnknownPathAnswersWithAstroNotFoundPage(
        string $lang
    ): void {
        $response = $this->get("/gibt-es-nicht?lang={$lang}");

        self::assertSame(404, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html("error-not-found.{$lang}.html"),
            (string) $response->getBody()
        );
        self::assertStringContainsString(
            'href="/kontakt"',
            (string) $response->getBody()
        );
    }

    public function testNotFoundWithoutLangShowsAllLangsPage(): void
    {
        $response = $this->get('/gibt-es-nicht');

        self::assertSame(404, $response->getStatusCode());
        $this->assertAllLangsAstroPage(
            $this->xpath($response),
            'not_found_title',
            'not_found',
            null
        );
    }

    public function testMissingAllLangsPageShowsMinimalPage(): void
    {
        self::assertTrue(unlink($this->html('fehler.html')));

        $response = $this->get('/gibt-es-nicht');

        $this->assertMinimalNotFoundPage(
            $response,
            'Laufzeitseite fehlt: fehler.html'
        );
    }

    #[DataProvider('brokenAllLangsPages')]
    public function testBrokenAllLangsPageShowsMinimalPage(
        string $blockLangs,
        string $problem
    ): void {
        $blocks = '';
        foreach (array_filter(explode(' ', $blockLangs)) as $lang) {
            $blocks .= "<section data-error-lang=\"{$lang}\">"
                . '<h1 data-error-title></h1>'
                . '<p data-error-message></p></section>';
        }
        $page = '<!DOCTYPE html><html lang="mul">'
            . '<head><title>kaputt</title></head>'
            . "<body>{$blocks}<p data-error-detail></p></body></html>";
        self::assertFileExists($this->html('fehler.html'));
        file_put_contents($this->html('fehler.html'), $page);

        $response = $this->get('/gibt-es-nicht');

        $this->assertMinimalNotFoundPage($response, $problem);
    }

    /**
     * Sprachen der Blöcke und die erwartete Problemzeile im Log. Ein
     * zusätzlicher Block fremder Sprache allein ist kein Fehler, die
     * Runtime entfernt ihn; hier fehlt jeweils ein Pflichtblock.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function brokenAllLangsPages(): iterable
    {
        yield 'ohne Sprachblöcke' => [
            '',
            '[data-error-lang="de"] fehlt',
        ];
        yield 'unbekannte Sprache statt en' => [
            'de fr',
            '[data-error-lang="en"] fehlt',
        ];
    }

    #[DataProvider('details')]
    public function testServerErrorWithoutLangShowsAllLangsPage(
        bool $details
    ): void {
        $response = $this->handleError(
            new RuntimeException('kaputt <b>x</b>'),
            $details,
            null
        );

        self::assertSame(500, $response->getStatusCode());
        $this->assertAllLangsAstroPage(
            $this->xpath($response),
            'title',
            'generic',
            $details ? 'kaputt <b>x</b>' : null
        );
        self::assertSame(
            $details ? 1 : 0,
            substr_count(
                (string) $response->getBody(),
                'kaputt &lt;b&gt;x&lt;/b&gt;'
            )
        );
    }

    /** @return iterable<string, array{bool}> */
    public static function details(): iterable
    {
        yield 'mit Details' => [true];
        yield 'ohne Details' => [false];
    }

    public function testServerErrorWithLangKeepsAstroErrorPage(): void
    {
        $response = $this->handleError(
            new RuntimeException('kaputt'),
            false,
            'en'
        );

        self::assertSame(500, $response->getStatusCode());
        $xpath = $this->xpath($response);
        $this->assertAstroPage($xpath, 'Error', 'en');
        self::assertSame(
            ErrorTexts::text('generic', 'en'),
            $this->text($xpath, '//*[@data-error-message]')
        );
        $blocks = $xpath->query('//*[@data-error-lang]');
        self::assertSame(0, $blocks->length);
    }

    public function testNotFoundWithLangKeepsAstroNotFoundPage(): void
    {
        $response = $this->handleError(
            new HttpNotFoundException(
                (new ServerRequestFactory())
                    ->createServerRequest('GET', '/x?lang=de')
            ),
            false,
            'de'
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html('error-not-found.de.html'),
            (string) $response->getBody()
        );
    }

    #[DataProvider('langs')]
    public function testValidTokenShowsPrivateOfferWithAllItemsAndSum(
        string $lang
    ): void {
        $offer = $this->offer();
        $token = $this->issueToken(self::OFFER);

        $response = $this->get(
            "/angebot?lang={$lang}&token=" . urlencode($token)
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html('angebot/privat/' . self::OFFER . ".{$lang}.html"),
            (string) $response->getBody()
        );
        $xpath = $this->xpath($response);
        self::assertSame($lang, $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            $offer['kunde'],
            $this->text($xpath, '//*[@data-offer-customer]')
        );
        $rows = $xpath->query('//*[@data-offer-item]');
        self::assertSame(count($offer['posten']), $rows->length);
        $total = 0;
        foreach ($offer['posten'] as $index => $posten) {
            $row = $rows->item($index);
            self::assertInstanceOf(DOMElement::class, $row);
            $cells = $this->cellTexts($row);
            self::assertSame($posten['text'][$lang], $cells[0]);
            self::assertSame((string) $posten['menge'], $cells[1]);
            self::assertSame(
                $this->money($posten['einzelpreis'], $lang),
                $cells[2]
            );
            $amount = $posten['menge'] * $posten['einzelpreis'];
            self::assertSame($this->money($amount, $lang), $cells[3]);
            $total += $amount;
        }
        self::assertGreaterThan(0, $total);
        self::assertSame(
            $this->money($total, $lang),
            $this->normalize($this->text($xpath, '//*[@data-offer-total]'))
        );
        self::assertSame(
            'noindex, nofollow',
            $this->attr($xpath, '//meta[@name="robots"]', 'content')
        );
    }

    #[DataProvider('langs')]
    public function testWithoutTokenShowsPublicOfferPageWithoutCustomer(
        string $lang
    ): void {
        $offer = $this->offer();

        $response = $this->get("/angebot?lang={$lang}");

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringEqualsFile(
            $this->html("angebot/{$lang}/index.html"),
            $body
        );
        self::assertSame(
            1,
            $this->xpath($response)->query('//main//h1')->length
        );
        self::assertStringNotContainsString($offer['kunde'], $body);
        self::assertStringNotContainsString(self::OFFER, $body);
    }

    #[DataProvider('langs')]
    public function testInvalidTokenAnswers403WithTemplateErrorPage(
        string $lang
    ): void {
        $expired = $this->buildTokenService()->add(self::OFFER, time() - 10);
        foreach (['falsch', $expired] as $token) {
            $response = $this->get(
                "/angebot?lang={$lang}&token=" . urlencode($token)
            );

            self::assertSame(403, $response->getStatusCode());
            $body = (string) $response->getBody();
            self::assertStringEqualsFile(
                $this->html("error-token-invalid.{$lang}.html"),
                $body
            );
            self::assertStringContainsString('href="/kontakt"', $body);
            self::assertStringNotContainsString($this->offer()['kunde'], $body);
        }
    }

    public function testTokenIssuedForOfferButNotForProfileWithoutPage(): void
    {
        self::assertNotSame('', $this->issueToken(self::OFFER));

        $tester = $this->tokenCommand('keine-seite');

        self::assertNotSame(0, $tester->getStatusCode());
        self::assertStringContainsString(
            'hat keine Seite',
            $tester->getDisplay()
        );
    }

    public function testNoPublicFileOrPageNamesCustomerItemsOrProfile(): void
    {
        $offer = $this->offer();
        $secrets = [$offer['kunde'], self::OFFER];
        foreach ($offer['posten'] as $posten) {
            array_push($secrets, ...array_values($posten['text']));
        }
        $files = [];
        foreach ([$this->root . '/public', $this->html('')] as $base) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $base,
                    FilesystemIterator::SKIP_DOTS
                )
            );
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $files[] = $file->getPathname();
                }
            }
        }
        self::assertNotEmpty($files);
        $private = $this->html('angebot/privat/');
        $checked = 0;
        foreach ($files as $path) {
            if (str_starts_with($path, $private)) {
                continue;
            }
            $content = (string) file_get_contents($path);
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $content, $path);
            }
            $checked++;
        }
        self::assertGreaterThan(10, $checked);
        self::assertFileExists(
            $this->html('angebot/privat/' . self::OFFER . '.de.html')
        );
    }

    #[DataProvider('langs')]
    public function testAcceptWithValidTokenConfirmsAndMailsOnce(
        string $lang
    ): void {
        $this->startSink();
        $token = $this->issueToken(self::OFFER);

        $response = $this->accept($lang, $token, '203.0.113.80');

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringEqualsFile(
            $this->html("angebot/{$lang}/angenommen.html"),
            $body
        );
        $xpath = $this->xpath($response);
        self::assertSame($lang, $this->attr($xpath, '//html', 'lang'));
        $this->element($xpath, '//*[@data-offer-accepted]');
        self::assertStringNotContainsString($this->offer()['kunde'], $body);
        self::assertFileExists($this->marker(self::OFFER));
        $mails = $this->mails();
        self::assertCount(1, $mails);
        self::assertStringContainsString('To: kontakt@beispiel.de', $mails[0]);
        self::assertStringContainsString('Profil: ' . self::OFFER, $mails[0]);
        self::assertSame(
            1,
            preg_match('/Zeitpunkt: (\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ)/', $mails[0], $time)
        );
        self::assertSame(
            $time[1] . "\n",
            file_get_contents($this->marker(self::OFFER))
        );
    }

    public function testSecondAcceptAnswersSameConfirmationWithoutMail(): void
    {
        $this->startSink();
        $token = $this->issueToken(self::OFFER);

        $first = $this->accept('de', $token, '203.0.113.81');
        $second = $this->accept('de', $token, '203.0.113.82');

        self::assertSame(200, $second->getStatusCode());
        self::assertSame((string) $first->getBody(), (string) $second->getBody());
        self::assertCount(1, $this->mails());
    }

    #[DataProvider('langs')]
    public function testAcceptWithoutOrWithInvalidTokenAnswers403(
        string $lang
    ): void {
        $this->startSink();
        $expired = $this->buildTokenService()->add(self::OFFER, time() - 10);

        foreach (['', 'falsch', $expired] as $index => $token) {
            $response = $this->accept($lang, $token, '203.0.113.9' . $index);

            self::assertSame(403, $response->getStatusCode());
            self::assertStringEqualsFile(
                $this->html("error-token-invalid.{$lang}.html"),
                (string) $response->getBody()
            );
        }
        self::assertSame([], $this->markers());
        self::assertSame([], $this->mails());
    }

    public function testAcceptWithoutTokenParameterAnswers403(): void
    {
        $this->startSink();

        $response = $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest(
                    'POST',
                    self::ACCEPT_PATH . '?lang=de',
                    ['REMOTE_ADDR' => '203.0.113.83']
                )
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([], $this->markers());
        self::assertSame([], $this->mails());
    }

    public function testTokenOfProfileWithoutOfferAcceptsNothing(): void
    {
        $this->startSink();
        $token = $this->buildTokenService()->add('keine-seite', null);

        $response = $this->accept('de', $token, '203.0.113.84');

        self::assertSame(403, $response->getStatusCode());
        self::assertStringEqualsFile(
            $this->html('error-token-invalid.de.html'),
            (string) $response->getBody()
        );
        self::assertSame([], $this->markers());
        self::assertSame([], $this->mails());
    }

    public function testAcceptAboveRateLimitAnswers429(): void
    {
        $this->startSink();
        $token = $this->issueToken(self::OFFER);
        $limit = (int) (new ConfigCompiled($this->root))
            ->get('CONTACT_MAX_POST');
        self::assertGreaterThan(0, $limit);

        for ($i = 1; $i <= $limit; $i++) {
            $response = $this->accept('en', $token, '203.0.113.85');
            self::assertSame(200, $response->getStatusCode());
        }
        $response = $this->accept('en', $token, '203.0.113.85');

        self::assertSame(429, $response->getStatusCode());
        $messages = $this->messages();
        self::assertSame(
            $messages->text('rate_limited_title', 'en'),
            $this->text($this->xpath($response), '//*[@data-error-title]')
        );
        self::assertCount(1, $this->mails());
        // Eine andere Absenderadresse hat ihr eigenes Fenster.
        $other = $this->accept('en', $token, '203.0.113.86');
        self::assertSame(200, $other->getStatusCode());
    }

    public function testFailedMailLeavesNoMarkerAndRetryWorks(): void
    {
        $token = $this->issueToken(self::OFFER);
        // Nichts lauscht auf Port 1: PHPMailer scheitert sofort.
        $this->useSmtp(1);

        $failed = $this->accept('de', $token, '203.0.113.87');

        self::assertSame(500, $failed->getStatusCode());
        self::assertNotSame(
            (string) file_get_contents($this->html('angebot/de/angenommen.html')),
            (string) $failed->getBody()
        );
        self::assertSame([], $this->markers());
        self::assertStringContainsString(
            'Angebot annehmen: Mail nicht gesendet',
            $this->logs()
        );

        $this->startSink();
        $retry = $this->accept('de', $token, '203.0.113.87');

        self::assertSame(200, $retry->getStatusCode());
        self::assertSame([self::OFFER], $this->markers());
        self::assertCount(1, $this->mails());
    }

    public function testTaskAngebotStatusListsAcceptedProfilesSorted(): void
    {
        $this->startSink();
        $token = $this->issueToken(self::OFFER);
        $tasks = $this->root . '/var/tasks';
        self::assertDirectoryDoesNotExist($this->root . '/var/state/angebote');
        $this->dispatchStatus($tasks, 'leer');
        self::assertSame(
            'ok',
            file_get_contents($tasks . '/results/leer.result')
        );

        $this->accept('de', $token, '203.0.113.88');
        // Ein zweites Angebot früherer Reihenfolge.
        file_put_contents(
            $this->marker('anna'),
            "2026-01-01T00:00:00Z\n"
        );
        $this->dispatchStatus($tasks, 'belegt');

        self::assertSame(
            "ok\nanna\n" . self::OFFER,
            file_get_contents($tasks . '/results/belegt.result')
        );
    }

    #[DataProvider('langs')]
    public function testPrivatePageFormPostsToRuntimeAndHintsWithoutScript(
        string $lang
    ): void {
        $token = $this->issueToken(self::OFFER);

        $response = $this->get(
            "/angebot?lang={$lang}&token=" . urlencode($token)
        );

        $xpath = $this->xpath($response);
        $form = '//form[@data-offer-accept]';
        self::assertSame('post', $this->attr($xpath, $form, 'method'));
        self::assertSame(
            self::ACCEPT_PATH,
            $this->attr($xpath, $form, 'action')
        );
        $script = $this->text($xpath, '//section//script');
        self::assertStringContainsString('window.location.search', $script);
        foreach ([self::OFFER, $this->offer()['kunde'], 'token='] as $secret) {
            self::assertStringNotContainsString($secret, $script);
        }
        $hint = $this->text($xpath, '//*[@data-offer-noscript]');
        self::assertStringContainsString(
            $lang === 'de' ? 'Ohne JavaScript' : 'Without JavaScript',
            $hint
        );
        self::assertSame(
            1,
            $xpath->query('//*[@data-offer-noscript]//a[@href="/kontakt"]')->length
        );
    }

    /** @return iterable<string, array{string}> */
    public static function langs(): iterable
    {
        foreach (self::LANGS as $lang) {
            yield $lang => [$lang];
        }
    }

    /**
     * Seite aus dem Astro-Build: Sprache, Titel mit Anzeigenamen und
     * Navigation mit dem Kontakt-Link.
     */
    private function assertAstroPage(
        DOMXPath $xpath,
        string $title,
        string $lang
    ): void {
        self::assertSame($lang, $this->attr($xpath, '//html', 'lang'));
        self::assertSame(
            $title . ' | Sohle und Naht Demo',
            $this->text($xpath, '//title')
        );
        self::assertSame(
            1,
            $xpath->query('//header//nav//a[@href="/kontakt"]')->length
        );
    }

    /**
     * Fehlerseite ohne Sprache aus fehler.html: html mit lang="mul", je
     * Sprache aus CONTENT_LANGS ein Block mit lang, Titel und Meldung
     * aus ErrorTexts in deren Reihenfolge, Design der Vorlage (Name der
     * Site, Hintergrund am body), Detail nur mit Text.
     */
    private function assertAllLangsAstroPage(
        DOMXPath $xpath,
        string $titleKey,
        string $messageKey,
        ?string $detail
    ): void {
        self::assertSame(
            'mul',
            $this->element($xpath, '//html')->getAttribute('lang')
        );
        self::assertSame(0, $xpath->query('//nav')->length);
        self::assertSame(
            'Sohle und Naht Demo',
            $this->text($xpath, '//*[@data-site-name]')
        );
        $body = '//body[contains(@class, "bg-neutral-200")]';
        $this->element($xpath, $body);
        $langs = [];
        $blocks = $xpath->query('//*[@data-error-lang]') ?: [];
        foreach ($blocks as $block) {
            self::assertInstanceOf(DOMElement::class, $block);
            $lang = $block->getAttribute('data-error-lang');
            $langs[] = $lang;
            self::assertSame($lang, $block->getAttribute('lang'));
            $base = "//*[@data-error-lang=\"{$lang}\"]";
            self::assertSame(
                ErrorTexts::text($titleKey, $lang),
                $this->text($xpath, "{$base}//*[@data-error-title]")
            );
            self::assertSame(
                ErrorTexts::text($messageKey, $lang),
                $this->text($xpath, "{$base}//*[@data-error-message]")
            );
        }
        self::assertSame(self::LANGS, $langs);
        if ($detail === null) {
            self::assertSame(
                0,
                $xpath->query('//*[@data-error-detail]')->length
            );
            return;
        }
        self::assertSame(
            $detail,
            $this->text($xpath, '//*[@data-error-detail]')
        );
        self::assertSame(0, $xpath->query('//main//b')->length);
    }

    /**
     * 404 mit der festen Minimalseite des ErrorHandlers statt der
     * Seite der Vorlage: html mit lang="mul", je Sprache ein section
     * mit lang, Titel und Meldung aus ErrorTexts; im Log der Instanz
     * der Rückfall mit seiner Ursache.
     */
    private function assertMinimalNotFoundPage(
        ResponseInterface $response,
        string $cause
    ): void {
        self::assertSame(404, $response->getStatusCode());
        $xpath = $this->xpath($response);
        self::assertSame('mul', $this->attr($xpath, '//html', 'lang'));
        $langs = [];
        foreach ($xpath->query('//body/section') ?: [] as $section) {
            self::assertInstanceOf(DOMElement::class, $section);
            $langs[] = $section->getAttribute('lang');
        }
        self::assertSame(self::LANGS, $langs);
        foreach (self::LANGS as $lang) {
            $base = "//body/section[@lang=\"{$lang}\"]";
            self::assertSame(
                ErrorTexts::text('not_found_title', $lang),
                $this->text($xpath, "{$base}/h1")
            );
            self::assertSame(
                ErrorTexts::text('not_found', $lang),
                $this->text($xpath, "{$base}/p")
            );
        }
        $foreign = '//*[@data-error-lang or @data-site-name] | //nav';
        self::assertSame(0, $xpath->query($foreign)->length);

        $logFile = $this->root . '/var/log/error.log';
        self::assertFileExists($logFile);
        $log = (string) file_get_contents($logFile);
        self::assertStringContainsString(
            'Fehlerseite nicht darstellbar, feste Minimalseite',
            $log
        );
        // Monolog schreibt den Kontext als JSON; die Meldung selbst
        // steht unmaskiert in der Zeile.
        self::assertStringContainsString($cause, $log);
    }

    private function handleError(
        Throwable $exception,
        bool $details,
        ?string $lang
    ): ResponseInterface {
        $context = AppContext::fromConfig(
            new ConfigCompiled($this->root),
            $this->root,
            dirname($this->root),
            ''
        );
        return (new ErrorHandler($context))(
            (new ServerRequestFactory())->createServerRequest(
                'GET',
                $lang === null ? '/' : "/?lang={$lang}"
            ),
            $exception,
            $details,
            false,
            false
        );
    }

    /**
     * Inhalt von angebote/demo-kundin.yaml der Vorlage.
     *
     * @return array{kunde: string, posten: list<array{text: array<string, string>, menge: int, einzelpreis: int}>}
     */
    private function offer(): array
    {
        $file = $this->handwerkRoot() . '/fixtures/angebote/'
            . self::OFFER . '.yaml';
        $data = Yaml::parseFile($file);
        self::assertIsArray($data);
        return $data;
    }

    /** Betrag in Cent wie die Seite ihn zeigt (Leerzeichen normalisiert). */
    private function money(int $cents, string $lang): string
    {
        $amount = $cents / 100;
        return $lang === 'de'
            ? number_format($amount, 2, ',', '.') . ' €'
            : '€' . number_format($amount, 2, '.', ',');
    }

    /** Geschützte Leerzeichen der Zahlenformate als Leerzeichen. */
    private function normalize(string $text): string
    {
        return str_replace(["\u{a0}", "\u{202f}"], ' ', $text);
    }

    /** @return list<string> Text der Zellen einer Tabellenzeile */
    private function cellTexts(DOMElement $row): array
    {
        $texts = [];
        foreach ($row->getElementsByTagName('td') as $cell) {
            $texts[] = $this->normalize(trim($cell->textContent));
        }
        return $texts;
    }

    private function tokenCommand(string $profile): CommandTester
    {
        $tester = new CommandTester(
            new TokenCommand(new CliContext($this->root))
        );
        $tester->execute([
            'pipeline' => 'dev',
            'action' => 'add',
            'profile' => $profile,
            '--no-expiry' => true,
        ]);
        return $tester;
    }

    /** Stellt ein Token über den Befehl token der CLI aus. */
    private function issueToken(string $profile): string
    {
        $tester = $this->tokenCommand($profile);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        return trim($tester->getDisplay());
    }

    /** POST /angebot/annehmen; ein Absender je IP. */
    private function accept(
        string $lang,
        string $token,
        string $ip
    ): ResponseInterface {
        $query = "lang={$lang}" . ($token === ''
            ? ''
            : '&token=' . urlencode($token));
        return $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest(
                    'POST',
                    self::ACCEPT_PATH . '?' . $query,
                    ['REMOTE_ADDR' => $ip]
                )
        );
    }

    private function marker(string $profile): string
    {
        return $this->root . '/var/state/angebote/' . $profile
            . '.angenommen';
    }

    /** @return list<string> Profile mit Markierung, sortiert */
    private function markers(): array
    {
        $files = glob($this->root . '/var/state/angebote/*.angenommen');
        $profiles = array_map(
            static fn (string $file): string => basename($file, '.angenommen'),
            $files === false ? [] : $files
        );
        sort($profiles);
        return $profiles;
    }

    /** @return list<string> beim SMTP-Empfänger angekommene Mails */
    private function mails(): array
    {
        $files = glob($this->mailDir . '/*.eml');
        sort($files);
        return array_map(
            static fn (string $file): string => (string) file_get_contents($file),
            $files === false ? [] : $files
        );
    }

    private function logs(): string
    {
        $text = '';
        // Die Laufzeit legt log/ neben dem Test-Root an (Deploy-Root).
        foreach (glob(dirname($this->root) . '/log/*') ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }
        return $text;
    }

    /** Startet den SMTP-Empfänger und lenkt den Versand der Instanz um. */
    private function startSink(): void
    {
        $this->stopSink();
        $this->mailDir = $this->root . '/var/test-mails';
        mkdir($this->mailDir, 0775, true);
        $process = proc_open(
            [PHP_BINARY, self::SINK, $this->mailDir],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $this->sink = $process;
        $port = (int) trim((string) fgets($pipes[1]));
        fclose($pipes[1]);
        self::assertGreaterThan(0, $port, 'SMTP-Empfänger startet nicht');
        $this->useSmtp($port);
    }

    private function stopSink(): void
    {
        if ($this->sink !== null) {
            proc_terminate($this->sink);
            proc_close($this->sink);
            $this->sink = null;
        }
    }

    /**
     * Kompiliert die Laufzeit-Konfiguration neu: SMTP an 127.0.0.1:$port
     * ohne Verschlüsselung statt MAIL_STDOUT. Die Pipeline dev nimmt SMTP_*
     * nicht in die Laufzeit auf, daher gilt die Phase der Pipeline preview
     * mit den Werten von dev (Überschreibungen wie von der CLI).
     */
    private function useSmtp(int $port): void
    {
        $dev = $this->pipelineConfig()->values('dev', 'runtime');
        $keep = [
            'APP_BASE_PATH', 'TEMPLATE_PATH', 'CONTENT_LANGS',
            'APP_LOG_CHANNEL', 'MAIL_TO_EMAIL',
        ];
        $overrides = array_intersect_key($dev, array_flip($keep)) + [
            'TRUST_PROXY' => '0',
            'MAIL_STDOUT' => '0',
            'SMTP_HOST' => '127.0.0.1',
            'SMTP_PORT' => (string) $port,
            'SMTP_USER' => 'sink',
            'SMTP_PASS' => 'sink',
            'SMTP_ENCRYPTION' => 'none',
            'SMTP_FROM_EMAIL' => 'angebot@beispiel.de',
            'SMTP_FROM_NAME' => 'Sohle und Naht Demo',
            // Pflichtwerte der Deploy-Phase von preview; die Laufzeit
            // liest sie nicht.
            'APP_ROOT_URL' => 'https://beispiel.invalid',
            'SFTP_SERVER_DIR' => '/unbenutzt',
            'SFTP_HOST' => 'unbenutzt.invalid',
            'SFTP_USER' => 'unbenutzt',
            'SFTP_PASS' => 'unbenutzt',
            'SSH_KNOWN_HOST_LINE' => 'unbenutzt',
        ];
        $this->pipelineConfig()->compile('preview', 'runtime', null, $overrides);
    }

    /** Legt die Aufgabe angebot_status ab und löst sie aus. */
    private function dispatchStatus(string $tasks, string $id): void
    {
        if (!is_dir($tasks)) {
            mkdir($tasks, 0775, true);
        }
        file_put_contents(
            "{$tasks}/20261205T000000Z-{$id}.ini",
            "[task]\ntype=angebot_status\ntask_id={$id}\n"
        );
        ob_start();
        try {
            $response = $this->get('/tasks/dispatch');
        } finally {
            ob_end_clean();
        }
        self::assertSame(200, $response->getStatusCode());
    }

    /** Vorlage ohne node_modules, .astro und dist; node_modules als Symlink. */
    private function copyHandwerk(string $modules): void
    {
        $source = $this->projectTemplateRoot();
        $target = $this->handwerkRoot();
        foreach (scandir($source) ?: [] as $item) {
            $skip = array_merge(['.', '..'], self::SKIPPED);
            if (in_array($item, $skip, true)) {
                continue;
            }
            $path = $source . '/' . $item;
            is_dir($path)
                ? $this->copyDir($path, $target . '/' . $item)
                : $this->copyFile($path, $target . '/' . $item);
        }
        symlink($modules, $target . '/node_modules');
    }

    /** @param array<string, string> $values */
    private function configure(array $values): void
    {
        $file = $this->pipelineFile('dev');
        $yaml = (string) file_get_contents($file);
        foreach ($values as $key => $value) {
            $yaml = (string) preg_replace(
                '/^(\s*' . preg_quote($key, '/') . ':\s*).*$/m',
                '${1}' . $value,
                $yaml,
                1,
                $count
            );
            self::assertSame(1, $count, $key);
        }
        file_put_contents($file, $yaml);
        $config = $this->pipelineConfig();
        $config->compile('dev', 'runtime');
    }

    private function buildSite(): void
    {
        $tester = new CommandTester(
            new BuildCommand(new CliContext($this->root))
        );
        $exitCode = $tester->execute([
            'pipeline' => 'dev',
            'task' => 'site',
        ]);
        $display = $tester->getDisplay();
        self::assertSame(0, $exitCode, $display);
        foreach (['Kontakt-HTML: OK', 'Laufzeitseiten: OK'] as $line) {
            self::assertStringContainsString($line, $display);
        }
    }

    private function saveSnapshot(): string
    {
        $base = sys_get_temp_dir() . '/handwerk-runtime-'
            . bin2hex(random_bytes(6));
        $snapshot = $base . '/snapshot';
        $this->copyDir(
            $this->root . '/var/cache/html',
            $snapshot . '/html'
        );
        $this->copyDir($this->root . '/public', $snapshot . '/public');
        return $snapshot;
    }

    /** Ersetzt var/cache/html und public/ durch das Ergebnis des Builds. */
    private function restoreSnapshot(string $snapshot): void
    {
        $this->clearHtml();
        $this->copyDir($snapshot . '/html', $this->html(''));
        $this->copyDir($snapshot . '/public', $this->root . '/public');
    }

    /** Leert var/cache/html. */
    private function clearHtml(): void
    {
        self::removeTree($this->html(''));
        mkdir($this->html(''), 0775, true);
    }

    /** Entfernt Symlinks unter $dir, ohne ihnen zu folgen. */
    private static function unlinkSymlinks(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                self::unlinkSymlinks($path);
            }
        }
    }

    /** Löscht $dir rekursiv; Symlinks werden entfernt, nie verfolgt. */
    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                self::removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    private function handwerkRoot(): string
    {
        return $this->root . '/' . self::HANDWERK;
    }

    private function html(string $relative): string
    {
        return $this->root . '/var/cache/html/' . $relative;
    }

    private function messages(): ContactMessages
    {
        $form = ContactForm::load(
            $this->handwerkRoot(),
            $this->runtimeRoot()
        );
        return ContactMessages::load(
            $this->handwerkRoot(),
            $this->runtimeRoot(),
            $form,
            self::LANGS
        );
    }

    /** @return array{captcha_id: string, solution_text: string} */
    private function challengeFor(string $ip): array
    {
        return $this->buildCaptchaService()
            ->createChallenge($this->ipHashFor($ip));
    }

    private function get(string $uri): ResponseInterface
    {
        return $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest('GET', $uri)
        );
    }

    /** @param array<string, string> $body */
    private function post(
        string $ip,
        string $lang,
        array $body
    ): ResponseInterface {
        return $this->app()->handle(
            (new ServerRequestFactory())
                ->createServerRequest(
                    'POST',
                    "/kontakt?lang={$lang}",
                    ['REMOTE_ADDR' => $ip]
                )
                ->withParsedBody($body)
        );
    }

    private function xpath(ResponseInterface $response): DOMXPath
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8">' . (string) $response->getBody()
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return new DOMXPath($doc);
    }

    private function element(DOMXPath $xpath, string $query): DOMElement
    {
        $nodes = $xpath->query($query);
        self::assertSame(1, $nodes->length, $query);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);
        return $node;
    }

    private function attr(
        DOMXPath $xpath,
        string $query,
        string $name
    ): string {
        return $this->element($xpath, $query)->getAttribute($name);
    }

    private function inputValue(DOMXPath $xpath, string $name): string
    {
        $query = "//input[@name=\"{$name}\"]";
        return $this->attr($xpath, $query, 'value');
    }

    private function text(DOMXPath $xpath, string $query): string
    {
        return trim($this->element($xpath, $query)->textContent);
    }
}
