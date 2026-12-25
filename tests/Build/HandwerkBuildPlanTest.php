<?php

declare(strict_types=1);

use App\Cli\Site\BuildPlan;
use App\Testing\Package;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/** Build-Plan der Handwerk-Vorlage: watch-Pfade des Astro-Befehls. */
final class HandwerkBuildPlanTest extends TestCase
{
    public function testRealHandwerkPlanDeclaresWatchPaths(): void
    {
        $plan = BuildPlan::load(
            Package::root(),
            Package::root(),
            VORLAGE_ROOT
        );

        self::assertSame(
            ['src/', 'build/', 'build.mjs', 'astro.config.mjs'],
            array_column($plan->watchPaths(), 'path')
        );
    }

    public function testPlanDeclaresOfferPagesAndContentSchema(): void
    {
        $plan = Yaml::parseFile(VORLAGE_ROOT . '/build/build-plan.yaml');
        $command = $plan['builders'][0]['command'];

        foreach ([
            'angebot/{lang}/index.html',
            'angebot/{lang}/angenommen.html',
            'error-token-invalid.{lang}.html',
        ] as $output) {
            self::assertContains($output, $command['outputs']);
        }
        self::assertContains(
            ['schema' => 'angebot.schema.json', 'content' => 'angebote/'],
            $command['schemas']
        );
    }

    public function testSiteDeclaresAcceptModuleOutsideAnyPage(): void
    {
        $site = Yaml::parseFile(VORLAGE_ROOT . '/build/site.yaml');

        self::assertSame('php/Runtime', $site['runtime_php']);
        self::assertContains(
            [
                'module' => 'Vorlage\\Handwerk\\Runtime\\AngebotModule',
                'path' => '/angebot/annehmen',
            ],
            $site['modules']
        );
        self::assertNotContains(
            '/angebot/annehmen',
            array_column($site['pages'], 'path')
        );
    }

    public function testSiteDeclaresOfferAsTokenPage(): void
    {
        $site = Yaml::parseFile(VORLAGE_ROOT . '/build/site.yaml');

        self::assertContains(
            [
                'path' => '/angebot',
                'artifact' => 'angebot/{lang}/index.html',
                'private_artifact' => 'angebot/privat/{profile}.{lang}.html',
            ],
            $site['pages']
        );
    }
}
