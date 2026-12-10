<?php

declare(strict_types=1);

namespace Drupal\cove_custom\StackMiddleware;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Redirects /index.php/{path} to /{path}, so cached links never carry it.
 */
final class IndexPhpRedirect implements HttpKernelInterface {

  public function __construct(
    private readonly HttpKernelInterface $httpKernel,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
    if ($type !== self::MAIN_REQUEST
      || !in_array($request->getMethod(), ['GET', 'HEAD'], TRUE)
      || $request->getBaseUrl() !== '/index.php') {
      return $this->httpKernel->handle($request, $type, $catch);
    }
    // Browsers read //host and /\host as another site: keep one leading slash.
    $target = '/' . ltrim($request->getPathInfo(), '/\\');
    $query = (string) $request->server->get('QUERY_STRING', '');
    if ($query !== '') {
      $target .= '?' . $query;
    }
    return new RedirectResponse($target, Response::HTTP_MOVED_PERMANENTLY);
  }

}
