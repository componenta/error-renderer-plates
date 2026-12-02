<?php

declare(strict_types=1);

namespace Componenta\Error\Renderer;

use Componenta\Error\Context\ErrorContextAttribute;
use Componenta\Error\Context\HttpErrorContextInterface;
use Componenta\Error\ErrorContextInterface;
use Componenta\Error\ErrorOccurrence;
use Componenta\Error\Http\HttpStatusResolver;
use InvalidArgumentException;
use League\Plates\Engine;
use League\Plates\Template\ResolveTemplatePath\NameAndFolderResolveTemplatePath;
use RuntimeException;
use Throwable;

/**
 * Template-based error renderer using League Plates.
 */
readonly class PlatesRenderer implements ErrorRendererInterface
{
    /** @var array<class-string<Throwable>|int, string> */
    private array $templateMap;

    /**
     * @param string $defaultTemplate Default template name
     * @param bool $debug Pass debug info to templates
     * @param array<class-string<Throwable>|int, string> $templateMap Exception type or HTTP code to template mapping
     */
    public function __construct(
        private Engine $engine,
        private string $defaultTemplate = 'error',
        private bool $debug = false,
        array $templateMap = [],
    ) {
        $this->templateMap = self::snapshotTemplateMap($templateMap);
    }

    /**
     * @param array<array-key, mixed> $templateMap
     * @return array<class-string<Throwable>|int, non-empty-string>
     */
    private static function snapshotTemplateMap(array $templateMap): array
    {
        $snapshot = [];
        foreach ($templateMap as $key => $template) {
            if ((!is_int($key) && !is_a($key, Throwable::class, true))
                || (is_int($key) && ($key < 400 || $key > 599))
                || !is_string($template) || $template === '') {
                throw new InvalidArgumentException('Invalid error template mapping.');
            }
            $snapshot[$key] = $template;
        }
        return $snapshot;
    }

    public function render(ErrorOccurrence $error, ErrorContextInterface $context): RenderedError
    {
        $exception = $error->exception;
        $status = $this->statusCode($exception, $context);
        $bufferLevel = ob_get_level();
        try {
            $content = $this->engine->render(
                $this->resolveTemplate($exception, $status),
                $this->buildPayload($error, $context, $status),
            );
            if (ob_get_level() !== $bufferLevel) {
                throw new RuntimeException('Unexpected Plates output buffer state.');
            }
        } catch (Throwable $failure) {
            while (ob_get_level() > $bufferLevel) {
                $currentLevel = ob_get_level();
                try {
                    @ob_end_clean();
                } catch (Throwable) { // @phpstan-ignore catch.neverThrown (PHP invokes the user output handler here.)
                    // Preserve the template failure if an output handler also fails.
                }
                if (ob_get_level() >= $currentLevel) {
                    break;
                }
            }
            throw $failure;
        }

        return new RenderedError($content, 'text/html; charset=utf-8');
    }

    public function supports(ErrorOccurrence $error, ErrorContextInterface $context): bool
    {
        return true;
    }

    /**
     * @return array{
     *     error: ErrorOccurrence,
     *     exception: Throwable,
     *     context: ErrorContextInterface,
     *     debug: bool,
     *     code: int,
     *     message: string,
     *     type: class-string<Throwable>,
     *     file?: string,
     *     line?: int,
     *     trace?: array<int, array<string, mixed>>,
     *     previous?: Throwable|null
     * }
     */
    private function buildPayload(ErrorOccurrence $error, ErrorContextInterface $context, int $status): array
    {
        $exception = $error->exception;
        $payload = [
            'error' => $error,
            'exception' => $exception,
            'context' => $context,
            'debug' => $this->debug,
            'code' => $status,
            'message' => $exception->getMessage(),
            'type' => $exception::class,
        ];

        if ($this->debug) {
            $payload['file'] = $exception->getFile();
            $payload['line'] = $exception->getLine();
            $payload['trace'] = $exception->getTrace();
            $payload['previous'] = $exception->getPrevious();
        }

        return $payload;
    }

    private function resolveTemplate(Throwable $exception, int $code): string
    {
        foreach ($this->templateMap as $key => $template) {
            if (is_string($key) && $exception instanceof $key) {
                return $template;
            }
        }

        if (isset($this->templateMap[$code])) {
            return $this->templateMap[$code];
        }

        $statusTemplate = (string) $code;
        // Engine::exists() always uses directory lookup, even for a themed engine.
        $exists = $this->engine->getResolveTemplatePath() instanceof NameAndFolderResolveTemplatePath
            ? $this->engine->exists($statusTemplate)
            : $this->engine->make($statusTemplate)->exists();

        return $exists ? $statusTemplate : $this->defaultTemplate;
    }

    private function statusCode(Throwable $exception, ErrorContextInterface $context): int
    {
        if ($context instanceof HttpErrorContextInterface) {
            $status = $context->getAttribute(ErrorContextAttribute::HTTP_STATUS_CODE, null);
            if (is_int($status) && $status >= 400 && $status < 600) {
                return $status;
            }
            return (new HttpStatusResolver())->resolve($exception, $context);
        }
        $code = $exception->getCode();
        return is_int($code) && $code >= 400 && $code < 600 ? $code : 500;
    }
}
