<?php

namespace Vorlage\Handwerk\Runtime;

use Gaksash\Runtime\Mail\MailMessage;
use Gaksash\Runtime\Module\SiteModule;
use Gaksash\Runtime\ResponseHelper;
use Gaksash\Runtime\Runtime;
use Gaksash\Runtime\Runtime\RuntimeLockRunner;
use Gaksash\Runtime\Security\TokenService;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteCollectorProxyInterface;

/**
 * Laufzeit-Modul der Handwerk-Vorlage: Die Kundin nimmt ihr Angebot auf
 * der privaten Seite an (POST am erklärten Pfad, /angebot/annehmen).
 *
 * Es nutzt nur öffentliche Namen der Laufzeit: Ratengrenze, Token-Prüfung,
 * Sprache, Mail, Aufgaben. Einziger Zustand ist eine Markierung je
 * Angebot (AngebotMarkierung). Die Bestätigung ist das Artefakt
 * angebot/{lang}/angenommen.html des Builds.
 */
final class AngebotModule implements SiteModule
{
    private const LIMIT_KEY = 'angebot_annehmen';
    private const PRIVATE_PAGE = 'angebot/privat/%s.%s.html';
    private const CONFIRMATION = 'angebot/%s/angenommen.html';
    private const LOCK_TIMEOUT_MS = 10000;

    /**
     * @param RouteCollectorProxyInterface<ContainerInterface|null>
     *     $routes Routengruppe am erklärten Pfad
     * @param array<string, mixed> $entry Eintrag aus modules in
     *     site.yaml
     */
    public function register(
        RouteCollectorProxyInterface $routes,
        Runtime $runtime,
        array $entry
    ): void {
        $config = $runtime->config();
        // Slim führt die zuletzt hinzugefügte Middleware zuerst aus:
        // erst Sprache, dann Ratengrenze, dann Token, dann die Route.
        $routes->post('', self::annehmen($runtime))
            ->add($runtime->tokenGate())
            ->add($runtime->rateLimit(
                self::LIMIT_KEY,
                (int) $config->get('CONTACT_MAX_POST'),
                (int) $config->get('RATE_LIMIT_WINDOW_SECONDS')
            ))
            ->add($runtime->lang());
    }

    /** @param array<string, mixed> $entry Eintrag aus site.yaml */
    public function taskHandlers(
        Runtime $runtime,
        array $entry
    ): array {
        return [new AngebotStatusTaskHandler()];
    }

    private static function annehmen(Runtime $runtime): \Closure
    {
        return static function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ) use ($runtime): ResponseInterface {
            $lang = (string) $request->getAttribute('lang');
            $profile = self::offerProfile($runtime, $request, $lang);
            if ($profile === null) {
                return self::tokenInvalid($runtime, $response, $lang);
            }
            $markierung = new AngebotMarkierung($runtime->appRoot());
            $locks = new RuntimeLockRunner(
                $runtime->appRoot() . '/var/state/locks',
                self::LOCK_TIMEOUT_MS
            );
            $locks->runWithLock(
                'angebot-annehmen-' . $profile,
                static function () use ($runtime, $markierung, $profile): void {
                    if (!$markierung->exists($profile)) {
                        self::accept($runtime, $markierung, $profile);
                    }
                }
            );
            return ResponseHelper::html(
                $response,
                self::confirmation($runtime, $lang)
            );
        };
    }

    /**
     * Profil des Tokens, wenn es einen gültigen Namen hat und zu einem
     * Angebot gehört (private Seite im HTML-Cache); sonst null. Der
     * Token-Wächter reicht das Profil nicht weiter.
     */
    private static function offerProfile(
        Runtime $runtime,
        ServerRequestInterface $request,
        string $lang
    ): ?string {
        $token = (string) ($request->getQueryParams()['token'] ?? '');
        $profile = $runtime->tokens()->findProfileForToken($token);
        if ($profile === null || !TokenService::isValidProfile($profile)) {
            return null;
        }
        $page = sprintf(self::PRIVATE_PAGE, $profile, $lang);
        return $runtime->htmlCache()->getPageHtml($page) === null
            ? null
            : $profile;
    }

    /**
     * Sendet die Mail und schreibt danach die Markierung. Scheitert die
     * Mail (false oder Ausnahme), entsteht keine Markierung, die Anfrage
     * endet mit einem Fehler (500), ein neuer Versuch bleibt möglich.
     */
    private static function accept(
        Runtime $runtime,
        AngebotMarkierung $markierung,
        string $profile
    ): void {
        $zeitpunkt = gmdate('Y-m-d\TH:i:s\Z');
        $mail = new MailMessage(
            'Angebot',
            'Angebot angenommen',
            "Profil: {$profile}\nZeitpunkt: {$zeitpunkt}"
        );
        $cause = null;
        try {
            $sent = $runtime->mailer()->send($mail);
        } catch (\Throwable $error) {
            $sent = false;
            $cause = $error->getMessage();
        }
        if (!$sent) {
            $runtime->logger()->error(
                'Angebot annehmen: Mail nicht gesendet, keine Markierung',
                ['profil' => $profile, 'fehler' => $cause ?? 'send() false']
            );
            throw new \RuntimeException(
                'Angebot annehmen: Mail nicht gesendet'
            );
        }
        $markierung->write($profile, $zeitpunkt);
    }

    private static function confirmation(Runtime $runtime, string $lang): string
    {
        $path = sprintf(self::CONFIRMATION, $lang);
        $html = $runtime->htmlCache()->getPageHtml($path);
        if ($html === null) {
            throw new \RuntimeException("Laufzeitseite fehlt: {$path}");
        }
        return $html;
    }

    private static function tokenInvalid(
        Runtime $runtime,
        ResponseInterface $response,
        string $lang
    ): ResponseInterface {
        return ResponseHelper::errorFragment(
            $response,
            $runtime->htmlCache(),
            'token-invalid',
            $lang,
            403
        );
    }
}
