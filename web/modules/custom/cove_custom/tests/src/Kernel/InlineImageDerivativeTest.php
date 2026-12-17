<?php

declare(strict_types=1);

namespace Drupal\Tests\cove_custom\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\PublicStream;
use Drupal\cove_custom\Plugin\Filter\InlineImageDerivative;
use Drupal\filter\FilterPluginCollection;
use Drupal\filter\Plugin\FilterInterface;
use Drupal\image\Entity\ImageStyle;
use Drupal\Core\Test\TestDatabase;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests the inline image derivative filter.
 *
 * @group cove_custom
 */
#[\PHPUnit\Framework\Attributes\Group('cove_custom')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class InlineImageDerivativeTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'file', 'image', 'filter', 'user', 'cove_custom'];

  /**
   * The filter under test.
   */
  private FilterInterface $filter;

  /**
   * URL path of the public files directory, with a trailing slash.
   */
  private string $files;

  /**
   * Real public files directory, relative to the Drupal root.
   */
  private string $publicDirectory;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem(): void {
    parent::setUpFilesystem();
    // The filter maps URL paths to files, so it needs a real relative public
    // path instead of the default vfs:// one.
    $this->publicDirectory = (new TestDatabase($this->databasePrefix))->getTestSitePath() . '/files';
    $this->assertTrue(mkdir($this->publicDirectory, 0775, TRUE));
    $this->setSetting('file_public_path', $this->publicDirectory);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::service('file_system')->deleteRecursive(dirname($this->publicDirectory));
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'image']);

    foreach (InlineImageDerivative::WIDTHS as $width) {
      ImageStyle::create([
        'name' => InlineImageDerivative::STYLE_PREFIX . $width,
        'label' => (string) $width,
        'effects' => [
          [
            'id' => 'image_scale',
            'weight' => 1,
            'data' => ['width' => $width, 'height' => NULL, 'upscale' => FALSE],
          ],
        ],
      ])->save();
    }

    $this->createImage('public://big.png', 2000, 1000, 'png');
    $this->createImage('public://small.png', 600, 300, 'png');
    $this->createImage('public://anim.gif', 2000, 1000, 'gif');
    $this->createImage('public://dir/Big Photo.jpg', 2000, 1000, 'jpg');

    $this->files = '/' . trim(PublicStream::basePath(), '/') . '/';
    $collection = new FilterPluginCollection(\Drupal::service('plugin.manager.filter'), []);
    $this->filter = $collection->get('cove_inline_image_derivative');
  }

  /**
   * A scaled-down image gets the next style up, linked to the file.
   */
  public function testResizedAndLinked(): void {
    $src = $this->files . 'big.png';
    $html = $this->process('<p><img src="' . $src . '" width="400" height="200" alt="A big one" class="x"></p>');

    $this->assertStringContainsString('styles/cove_inline_480/public/big.png', $html);
    $this->assertStringContainsString('<a href="' . $src . '"><img', $html);
    $this->assertStringContainsString('alt="A big one"', $html);
    $this->assertStringContainsString('class="x"', $html);
    $this->assertStringContainsString('width="400"', $html);
  }

  /**
   * An image already in a link is resized but keeps the editor's link.
   */
  public function testExistingLinkKept(): void {
    $html = $this->process('<a href="https://example.com/page"><img src="' . $this->files . 'big.png" width="400"></a>');

    $this->assertStringContainsString('cove_inline_480', $html);
    $this->assertSame(1, substr_count($html, '<a '));
    $this->assertStringContainsString('href="https://example.com/page"', $html);
  }

  /**
   * Images that cannot or should not be resized are left as they are.
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('untouchedProvider')]
  public function testUntouched(string $markup): void {
    $markup = str_replace('FILES/', $this->files, $markup);
    $this->assertSame($markup, $this->process($markup));
  }

  /**
   * Markup the filter must not change.
   *
   * @return array<string, array{string}>
   *   Test cases.
   */
  public static function untouchedProvider(): array {
    return [
      'full size' => ['<img src="FILES/big.png" width="2000">'],
      'larger than the file' => ['<img src="FILES/small.png" width="900">'],
      'no gain over the file' => ['<img src="FILES/small.png" width="500">'],
      'wider than every style' => ['<img src="FILES/big.png" width="1700">'],
      'percent width' => ['<img src="FILES/big.png" width="50%">'],
      'style width auto' => ['<img src="FILES/big.png" style="width:auto" width="400">'],
      'no size' => ['<img src="FILES/big.png">'],
      'gif' => ['<img src="FILES/anim.gif" width="400">'],
      'external' => ['<img src="https://example.com/big.png" width="400">'],
      'missing file' => ['<img src="FILES/nope.png" width="400">'],
      'data uri' => ['<img src="data:image/png;base64,AAAA" width="400">'],
      'srcset' => ['<img src="FILES/big.png" srcset="FILES/big.png 2x" width="400">'],
      'derivative' => ['<img src="FILES/styles/large/public/big.png" width="400">'],
      'parent path' => ['<img src="FILES/../big.png" width="400">'],
      'encoded null byte' => ['<img src="FILES/big%00.png" width="400">'],
      'old resize copy' => ['<img src="FILES/resize/big-400x200.png" width="400">'],
      'image map' => ['<img src="FILES/big.png" usemap="#map" width="400">'],
      'picture' => ['<picture><img src="FILES/big.png" width="400"></picture>'],
    ];
  }

  /**
   * The inline style width wins over the width attribute.
   */
  public function testStyleWidth(): void {
    $html = $this->process('<img src="' . $this->files . 'big.png" style="float:left; width: 200px" width="1500">');
    $this->assertStringContainsString('cove_inline_240', $html);
  }

  /**
   * A height alone gives the width from the file ratio.
   */
  public function testHeightOnly(): void {
    // 2000x1000 shown 300 high is 600 wide.
    $html = $this->process('<img src="' . $this->files . 'big.png" height="300">');
    $this->assertStringContainsString('cove_inline_800', $html);
  }

  /**
   * Encoded file names and absolute URLs on the current host are resolved.
   */
  public function testEncodedAndAbsolute(): void {
    $host = \Drupal::request()->getSchemeAndHttpHost();
    $html = $this->process('<img src="' . $host . $this->files . 'dir/Big%20Photo.jpg" width="700">');
    $this->assertStringContainsString('cove_inline_800/public/dir/Big%20Photo.jpg', $html);
  }

  /**
   * Text without images is returned as is, with no cache tags.
   */
  public function testNoImage(): void {
    $result = $this->filter->process('<p>Hello</p>', 'en');
    $this->assertSame('<p>Hello</p>', $result->getProcessedText());
    $this->assertSame([], $result->getCacheTags());
  }

  /**
   * The output depends on the image styles and on the site URL.
   */
  public function testCacheTags(): void {
    $result = $this->filter->process('<img src="' . $this->files . 'big.png" width="400">', 'en');
    $this->assertContains('config:image.style.cove_inline_480', $result->getCacheTags());
    $this->assertContains('url.site', $result->getCacheContexts());
  }

  /**
   * A link around a decorative image gets a name; the last style width wins.
   */
  public function testEmptyAltAndLastStyleWidth(): void {
    $html = $this->process('<img src="' . $this->files . 'big.png" alt="" style="width: 900px; width: 200px">');
    $this->assertStringContainsString('aria-label="Open the full-size image"', $html);
    $this->assertStringContainsString('cove_inline_240', $html);
  }

  /**
   * Without one of the styles, images are left untouched.
   */
  public function testMissingStyle(): void {
    $style = ImageStyle::load(InlineImageDerivative::STYLE_PREFIX . '480');
    $this->assertNotNull($style);
    $style->delete();
    $collection = new FilterPluginCollection(\Drupal::service('plugin.manager.filter'), []);
    $filter = $collection->get('cove_inline_image_derivative');
    $markup = '<img src="' . $this->files . 'big.png" width="400">';
    $this->assertSame($markup, (string) $filter->process($markup, 'en')->getProcessedText());
  }

  /**
   * Runs the filter.
   */
  private function process(string $markup): string {
    return (string) $this->filter->process($markup, 'en')->getProcessedText();
  }

  /**
   * Writes a blank image of the given size.
   *
   * @param string $uri
   *   The file URI.
   * @param int<1, max> $width
   *   The width.
   * @param int<1, max> $height
   *   The height.
   * @param string $type
   *   The format: png, gif or jpg.
   */
  private function createImage(string $uri, int $width, int $height, string $type): void {
    $file_system = \Drupal::service('file_system');
    $directory = $file_system->dirname($uri);
    $this->assertTrue($file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY));
    $real_directory = $file_system->realpath($directory);
    $this->assertIsString($real_directory);
    $path = $real_directory . '/' . basename($uri);
    $image = imagecreatetruecolor($width, $height);
    $written = match ($type) {
      'png' => imagepng($image, $path),
      'gif' => imagegif($image, $path),
      'jpg' => imagejpeg($image, $path),
      default => throw new \InvalidArgumentException("Unknown image type $type."),
    };
    $this->assertTrue($written);
  }

}
