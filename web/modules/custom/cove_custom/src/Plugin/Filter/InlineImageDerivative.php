<?php

declare(strict_types=1);

namespace Drupal\cove_custom\Plugin\Filter;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StreamWrapper\PublicStream;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\filter\Attribute\Filter;
use Drupal\filter\FilterProcessResult;
use Drupal\filter\Plugin\FilterBase;
use Drupal\filter\Plugin\FilterInterface;
use Drupal\image\ImageStyleInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Serves resized copies of scaled-down images, replacing image_resize_filter.
 */
#[Filter(
  id: 'cove_inline_image_derivative',
  title: new TranslatableMarkup('Serve resized copies of scaled-down images'),
  description: new TranslatableMarkup('Images displayed smaller than their file use a resized copy, linked to the original file.'),
  type: FilterInterface::TYPE_TRANSFORM_IRREVERSIBLE,
  weight: 10,
)]
final class InlineImageDerivative extends FilterBase implements ContainerFactoryPluginInterface {

  /**
   * Widths of the cove_inline_* image styles, smallest first.
   */
  public const WIDTHS = [160, 240, 320, 480, 800, 1200, 1600];

  /**
   * Image style id prefix, followed by the width.
   */
  public const STYLE_PREFIX = 'cove_inline_';

  /**
   * File extensions that are resized. GIF would lose its animation.
   */
  private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

  /**
   * The inline image styles keyed by width, loaded on first use.
   *
   * @var array<int, \Drupal\image\ImageStyleInterface>|null
   */
  protected ?array $styles = NULL;

  /**
   * The image factory.
   */
  protected ImageFactory $imageFactory;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The file URL generator.
   */
  protected FileUrlGeneratorInterface $fileUrlGenerator;

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

  /**
   * The cove_custom logger.
   */
  protected LoggerInterface $logger;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin id.
   * @param array<string, mixed> $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    $instance = new self($configuration, $plugin_id, $plugin_definition);
    $instance->imageFactory = $container->get('image.factory');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->fileUrlGenerator = $container->get('file_url_generator');
    $instance->requestStack = $container->get('request_stack');
    $instance->logger = $container->get('logger.factory')->get('cove_custom');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function process($text, $langcode): FilterProcessResult {
    $result = new FilterProcessResult($text);
    if (stripos($text, '<img') === FALSE) {
      return $result;
    }

    $styles = $this->getStyles();
    if ($styles === []) {
      return $result;
    }
    foreach ($styles as $style) {
      $result->addCacheableDependency($style);
    }
    // Only absolute URLs on the current host are resized.
    $result->addCacheContexts(['url.site']);

    $dom = Html::load($text);
    $changed = FALSE;
    // Copy the list first: wrapping an image in a link changes the live list.
    foreach (iterator_to_array($dom->getElementsByTagName('img')) as $image) {
      if ($this->resizeImage($image, $styles, $langcode)) {
        $changed = TRUE;
      }
    }

    if ($changed) {
      $result->setProcessedText(Html::serialize($dom));
    }
    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * @param bool $long
   *   Whether the long version is requested.
   */
  public function tips($long = FALSE): string {
    return (string) $this->t('Images displayed smaller than their file are served resized and link to the original.');
  }

  /**
   * Swaps the image for a resized copy and links it to the original.
   *
   * @param \DOMElement $image
   *   The <img> element.
   * @param array<int, \Drupal\image\ImageStyleInterface> $styles
   *   The inline image styles keyed by width.
   * @param string $langcode
   *   The language of the text.
   *
   * @return bool
   *   TRUE if the element was changed.
   */
  protected function resizeImage(\DOMElement $image, array $styles, string $langcode): bool {
    // Responsive images and image maps handle their sizes or links themselves.
    if ($image->hasAttribute('srcset') || $image->hasAttribute('usemap') || $image->hasAttribute('ismap')
      || ($image->parentNode instanceof \DOMElement && strtolower($image->parentNode->nodeName) === 'picture')) {
      return FALSE;
    }
    $src = trim($image->getAttribute('src'));
    $uri = $src === '' ? NULL : $this->toPublicUri($src);
    if ($uri === NULL) {
      return FALSE;
    }

    $extension = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
    if (!in_array($extension, self::EXTENSIONS, TRUE) || !in_array($extension, $this->imageFactory->getSupportedExtensions(), TRUE)) {
      return FALSE;
    }

    // A missing or unreadable file is not valid: the image stays as it is.
    $file = $this->imageFactory->get($uri);
    $file_width = $file->isValid() ? (int) $file->getWidth() : 0;
    $file_height = $file->isValid() ? (int) $file->getHeight() : 0;
    if ($file_width <= 0 || $file_height <= 0) {
      return FALSE;
    }

    $displayed_width = $this->getDisplayedWidth($image, $file_width, $file_height);
    if ($displayed_width === NULL || $displayed_width >= $file_width) {
      return FALSE;
    }

    $style = $this->pickStyle($styles, $displayed_width, $file_width);
    if ($style === NULL) {
      return FALSE;
    }

    $image->setAttribute('src', $this->fileUrlGenerator->transformRelative($style->buildUrl($uri)));

    $document = $image->ownerDocument;
    if (!$this->isInsideLink($image) && $image->parentNode !== NULL && $document !== NULL) {
      $link = $document->createElement('a');
      $link->setAttribute('href', $src);
      // A decorative image (empty alt) would leave the link without a name.
      if (trim($image->getAttribute('alt')) === '') {
        $link->setAttribute('aria-label', (string) $this->t('Open the full-size image', [], ['langcode' => $langcode]));
      }
      $image->parentNode->replaceChild($link, $image);
      $link->appendChild($image);
    }
    return TRUE;
  }

  /**
   * Maps an image URL to its public:// URI, if it is a file of this site.
   *
   * @param string $src
   *   The src attribute: relative, or absolute on the current host.
   *
   * @return string|null
   *   The public:// URI, or NULL for any other image.
   */
  protected function toPublicUri(string $src): ?string {
    $parts = parse_url($src);
    if ($parts === FALSE || !isset($parts['path'])) {
      return NULL;
    }
    if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], TRUE)) {
      return NULL;
    }

    $request = $this->requestStack->getCurrentRequest();
    if (isset($parts['host']) && ($request === NULL || strcasecmp($parts['host'], $request->getHost()) !== 0)) {
      return NULL;
    }

    $base_path = $request === NULL ? '' : $request->getBasePath();
    $prefix = $base_path . '/' . trim(PublicStream::basePath(), '/') . '/';
    $path = rawurldecode($parts['path']);
    // Control characters (an encoded NUL breaks getimagesize()) never match.
    if (preg_match('/[\x00-\x1F\x7F]/', $path) || !str_starts_with($path, $prefix)) {
      return NULL;
    }

    $target = substr($path, strlen($prefix));
    // Never resize an existing derivative (image styles, or the old
    // image_resize_filter copies), nor follow a path out of files.
    if ($target === '' || str_starts_with($target, 'styles/') || str_starts_with($target, 'resize/') || str_contains('/' . $target . '/', '/../')) {
      return NULL;
    }
    return 'public://' . $target;
  }

  /**
   * Returns the width the browser displays the image at, in pixels.
   *
   * @return int|null
   *   The width, or NULL when it cannot be known (percentages, auto, none).
   */
  protected function getDisplayedWidth(\DOMElement $image, int $file_width, int $file_height): ?int {
    // The inline style wins over the attributes, as in the browser.
    $style = $image->getAttribute('style');
    $width = $this->styleLength($style, 'width') ?? $this->attributeLength($image->getAttribute('width'));
    if ($width === FALSE) {
      return NULL;
    }
    if ($width !== NULL) {
      return $width;
    }

    // Only a height: derive the width from the file ratio.
    $height = $this->styleLength($style, 'height') ?? $this->attributeLength($image->getAttribute('height'));
    if (!is_int($height)) {
      return NULL;
    }
    return (int) round($height * $file_width / $file_height);
  }

  /**
   * Parses a width or height attribute.
   *
   * @return int|false|null
   *   Pixels, FALSE if set but not in pixels, NULL if not set.
   */
  protected function attributeLength(string $value): int|false|null {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }
    return $this->pixels($value);
  }

  /**
   * Reads a width or height declaration from an inline style.
   *
   * @return int|false|null
   *   Pixels, FALSE if declared but not in pixels, NULL if not declared.
   */
  protected function styleLength(string $style, string $property): int|false|null {
    if ($style === '' || !preg_match_all('/(?<![\w-])' . $property . '\s*:\s*([^;]+)/i', $style, $matches)) {
      return NULL;
    }
    // The browser applies the last declaration.
    return $this->pixels(trim((string) end($matches[1])));
  }

  /**
   * Converts "300" or "300px" to pixels.
   *
   * @return int|false
   *   Pixels, or FALSE for any other unit or value.
   */
  protected function pixels(string $value): int|false {
    if (!preg_match('/^(\d+(?:\.\d+)?)\s*(?:px)?$/i', $value, $matches)) {
      return FALSE;
    }
    $pixels = (int) round((float) $matches[1]);
    return $pixels > 0 ? $pixels : FALSE;
  }

  /**
   * Picks the smallest style at least as wide as displayed, if it saves bytes.
   *
   * @param array<int, \Drupal\image\ImageStyleInterface> $styles
   *   The inline image styles keyed by width, smallest first.
   * @param int $needed_width
   *   The displayed width (1x, like image_resize_filter did).
   * @param int $file_width
   *   The width of the original file.
   *
   * @return \Drupal\image\ImageStyleInterface|null
   *   The style, or NULL if the copy would not be smaller than the file.
   */
  protected function pickStyle(array $styles, int $needed_width, int $file_width): ?ImageStyleInterface {
    foreach ($styles as $width => $style) {
      if ($width >= $needed_width) {
        // A copy as wide as the file would only cost bytes.
        return $width < $file_width ? $style : NULL;
      }
    }
    // Displayed wider than every style: a smaller copy would look blurry.
    return NULL;
  }

  /**
   * Checks whether the element is inside a link.
   */
  protected function isInsideLink(\DOMElement $element): bool {
    for ($node = $element->parentNode; $node instanceof \DOMElement; $node = $node->parentNode) {
      if (strtolower($node->nodeName) === 'a') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Loads the inline image styles.
   *
   * @return array<int, \Drupal\image\ImageStyleInterface>
   *   The styles keyed by width, or an empty array if one is missing.
   */
  protected function getStyles(): array {
    if ($this->styles !== NULL) {
      return $this->styles;
    }

    $ids = [];
    foreach (self::WIDTHS as $width) {
      $ids[$width] = self::STYLE_PREFIX . $width;
    }
    $loaded = $this->entityTypeManager->getStorage('image_style')->loadMultiple(array_values($ids));

    $styles = [];
    foreach ($ids as $width => $id) {
      $style = $loaded[$id] ?? NULL;
      if (!$style instanceof ImageStyleInterface) {
        $this->logger->error('Image style @id is missing: inline images are not resized.', ['@id' => $id]);
        return $this->styles = [];
      }
      $styles[$width] = $style;
    }
    return $this->styles = $styles;
  }

}
