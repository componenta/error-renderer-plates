<?php

declare(strict_types=1);

namespace Componenta\Error\Renderer\Plates\Tests\Renderer;

use Componenta\Error\ErrorOccurrence;
use Componenta\Error\Context\CliContext;
use Componenta\Error\Renderer\PlatesRenderer;
use InvalidArgumentException;
use League\Plates\Engine;
use League\Plates\Template\Theme;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

#[TestDox('PlatesRenderer')]
final class PlatesRendererTest extends TestCase
{
    public function testRenderUsesInjectedEngine(): void
    {
        $dir = $this->createTemplateDirectory([
            'error.php' => 'message=<?= $this->e($message) ?>;code=<?= $code ?>;debug=<?= $debug ? "yes" : "no" ?>;id=<?= $this->e($error->id) ?>',
        ]);

        try {
            $renderer = new PlatesRenderer(new Engine($dir));

            $output = $renderer->render(new ErrorOccurrence(new RuntimeException('Plates renderer test', 500), 'ERR-test'), CliContext::fromArgv());
            self::assertSame('text/html; charset=utf-8', $output->contentType);
            self::assertSame($output->content, (string) $output);

            self::assertSame('message=Plates renderer test;code=500;debug=no;id=ERR-test', $output->content);
        } finally {
            $this->removeTemplateDirectory($dir);
        }
    }

    public function testRenderUsesStatusSpecificTemplateWhenItExists(): void
    {
        $dir = $this->createTemplateDirectory([
            'error.php' => 'default=<?= $code ?>',
            '404.php' => 'not-found=<?= $code ?>',
        ]);

        try {
            $renderer = new PlatesRenderer(new Engine($dir));

            $output = $renderer->render(new ErrorOccurrence(new RuntimeException('Not Found', 404), 'ERR-test'), CliContext::fromArgv());
            self::assertSame('text/html; charset=utf-8', $output->contentType);
            self::assertSame($output->content, (string) $output);

            self::assertSame('not-found=404', $output->content);
        } finally {
            $this->removeTemplateDirectory($dir);
        }
    }

    public function testThemeResolvesStatusTemplateAndDefault(): void
    {
        $dir = $this->createTemplateDirectory([
            'error.php' => 'theme-default=<?= $code ?>',
            '404.php' => 'theme-not-found=<?= $code ?>',
        ]);
        try {
            $renderer = new PlatesRenderer(Engine::fromTheme(Theme::new($dir)));
            $context = CliContext::fromArgv();
            $notFound = new ErrorOccurrence(new RuntimeException('Not Found', 404), 'ERR-theme');
            $unavailable = new ErrorOccurrence(new RuntimeException('Unavailable', 503), 'ERR-theme');

            self::assertSame('theme-not-found=404', $renderer->render($notFound, $context)->content);
            self::assertSame('theme-default=503', $renderer->render($unavailable, $context)->content);
        } finally {
            $this->removeTemplateDirectory($dir);
        }
    }

    public function testTemplateFlushingBeforeFailureDoesNotWriteToCaller(): void
    {
        $dir = $this->createTemplateDirectory([
            'error.php' => 'partial page<?php ob_flush(); throw new RuntimeException("Template failed");',
        ]);
        $level = ob_get_level();
        ob_start();
        try {
            echo 'caller';
            try {
                (new PlatesRenderer(new Engine($dir)))->render(
                    new ErrorOccurrence(new RuntimeException(), 'ERR-flush'),
                    CliContext::fromArgv(),
                );
                self::fail('The template failure must propagate.');
            } catch (RuntimeException $failure) {
                self::assertSame('Template failed', $failure->getMessage());
            }
            self::assertSame($level + 1, ob_get_level());
            self::assertSame('caller', ob_get_contents());
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $this->removeTemplateDirectory($dir);
        }
    }

    public function testUnfinishedTemplateSectionPreservesCallerBuffer(): void
    {
        $dir = $this->createTemplateDirectory([
            'error.php' => '<?php $this->start("diagnostics"); echo "section"; return;',
        ]);
        $renderer = new PlatesRenderer(new Engine($dir));
        $error = new ErrorOccurrence(new RuntimeException('Application error'), 'ERR-section');
        $level = ob_get_level();
        $failure = null;
        ob_start();
        try {
            echo 'caller output';
            try {
                $renderer->render($error, CliContext::fromArgv());
            } catch (RuntimeException $exception) {
                $failure = $exception;
            }
            $remainingLevel = ob_get_level();
            $callerOutput = ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $this->removeTemplateDirectory($dir);
        }

        self::assertSame($level + 1, $remainingLevel);
        self::assertSame('caller output', $callerOutput);
        self::assertSame('Unexpected Plates output buffer state.', $failure?->getMessage());
    }

    public function testTemplateMapPreservesOrderAndSnapshotsConfiguredNames(): void
    {
        $dir = $this->createTemplateDirectory([
            'status.php' => 'mapped status',
            'broad.php' => 'first matching class',
            'specific.php' => 'later matching class',
        ]);
        try {
            $statusTemplate = 'status';
            $renderer = new PlatesRenderer(new Engine($dir), templateMap: [
                404 => &$statusTemplate,
                RuntimeException::class => 'broad',
                UnexpectedValueException::class => 'specific',
            ]);
            $statusTemplate = 'changed';
            $context = CliContext::fromArgv();

            $typed = new ErrorOccurrence(new UnexpectedValueException('Not Found', 404), 'ERR-mapped');
            $status = new ErrorOccurrence(new LogicException('Not Found', 404), 'ERR-mapped');
            self::assertSame('first matching class', $renderer->render($typed, $context)->content);
            self::assertSame('mapped status', $renderer->render($status, $context)->content);
        } finally {
            $this->removeTemplateDirectory($dir);
        }
    }

    public function testDebugPassesSourceAndCauseToCustomTemplate(): void
    {
        $dir = $this->createTemplateDirectory([
            'error.php' => 'cause=<?= $this->e($previous->getMessage()) ?>;source=<?= (int) (is_file($file) && $line > 0) ?>;trace=<?= (int) is_array($trace) ?>',
        ]);
        try {
            $cause = new LogicException('Original cause');
            $error = new ErrorOccurrence(new RuntimeException('Application error', 500, $cause), 'ERR-debug');
            $renderer = new PlatesRenderer(new Engine($dir), debug: true);

            self::assertSame('cause=Original cause;source=1;trace=1', $renderer->render($error, CliContext::fromArgv())->content);
        } finally {
            $this->removeTemplateDirectory($dir);
        }
    }

    #[DataProvider('invalidTemplateMaps')]
    public function testRejectsInvalidTemplateMaps(array $templateMap): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PlatesRenderer(new Engine(), templateMap: $templateMap);
    }

    public static function invalidTemplateMaps(): iterable
    {
        yield 'non-error status' => [[200 => 'success']];
        yield 'non-exception class' => [[self::class => 'test']];
        yield 'non-string template' => [[500 => 5]];
        yield 'empty template' => [[500 => '']];
    }

    /**
     * @param array<string, string> $templates
     */
    private function createTemplateDirectory(array $templates): string
    {
        $dir = sys_get_temp_dir() . '/componenta-plates-renderer-' . bin2hex(random_bytes(6));
        mkdir($dir);

        foreach ($templates as $name => $contents) {
            file_put_contents($dir . '/' . $name, $contents);
        }

        return $dir;
    }

    private function removeTemplateDirectory(string $dir): void
    {
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($dir);
    }
}
