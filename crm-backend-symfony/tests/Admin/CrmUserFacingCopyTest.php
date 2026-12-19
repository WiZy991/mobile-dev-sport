<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use PHPUnit\Framework\TestCase;

final class CrmUserFacingCopyTest extends TestCase
{
    /** @return list<string> */
    private function forbiddenPhrases(): array
    {
        return [
            'scope name',
            'scope <code>name</code>',
            'maindoc',
            'SBER_ID_',
            'id_token',
            'userinfo',
            'identification',
            'granted</em>-событие',
            'GET /api/v1/trainings',
            'scripts/turnstile_gateway',
            'sub: {{',
            'X-Organization-Slug',
            'CFBundleShortVersionString',
            'миграции/импорт',
            'Authorization: Bearer',
            'long-poll',
            'state сессии',
            'кода авторизации',
            'Порядок вкладок (JSON)',
            'gateway_token',
            'config.ini',
            'В БД статус active',
            'ограничения БД',
        ];
    }

    public function testAdminTemplatesDoNotShowDeveloperNotes(): void
    {
        $hits = $this->findHits($this->adminTemplateFiles());
        self::assertSame([], $hits, "CRM templates still show developer notes:\n" . implode("\n", $hits));
    }

    public function testAdminFlashMessagesDoNotShowDeveloperNotes(): void
    {
        $hits = $this->findHits($this->adminControllerFiles(), flashOnly: true);
        self::assertSame([], $hits, "CRM flash messages still show developer notes:\n" . implode("\n", $hits));
    }

    /** @return list<string> */
    private function adminTemplateFiles(): array
    {
        return $this->filesUnder(dirname(__DIR__, 2) . '/templates/admin', ['twig']);
    }

    /** @return list<string> */
    private function adminControllerFiles(): array
    {
        return $this->filesUnder(dirname(__DIR__, 2) . '/src/Controller/Admin', ['php']);
    }

    /**
     * @param list<string> $extensions
     * @return list<string>
     */
    private function filesUnder(string $root, array $extensions): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            if (!in_array(strtolower($file->getExtension()), $extensions, true)) {
                continue;
            }
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private function findHits(array $files, bool $flashOnly = false): array
    {
        $hits = [];
        foreach ($files as $path) {
            $contents = (string) file_get_contents($path);
            $haystack = $flashOnly ? $this->flashStrings($contents) : $contents;
            foreach ($this->forbiddenPhrases() as $phrase) {
                if (str_contains($haystack, $phrase)) {
                    $hits[] = basename($path) . ': ' . $phrase;
                }
            }
        }

        return $hits;
    }

    private function flashStrings(string $php): string
    {
        preg_match_all("/addFlash\\([^;]+;/", $php, $matches);

        return implode("\n", $matches[0] ?? []);
    }
}
