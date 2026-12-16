<?php

namespace Larowlan\Tl\Tests\Tui;

use Larowlan\Tl\Tui\SizeProvider;
use PhpTui\Term\InformationProvider\ClosureInformationProvider;
use PhpTui\Term\TerminalInformation\Size;
use PHPUnit\Framework\TestCase;

/**
 * Tests remembering the size of the terminal.
 *
 * @group Tui
 */
class SizeProviderTest extends TestCase {

  /**
   * Tests the size is only looked up again after a reset.
   */
  public function testReset(): void {
    $lookups = 0;
    $provider = new SizeProvider(ClosureInformationProvider::new(function () use (&$lookups) {
      return new Size(24 + $lookups++, 80);
    }));
    $this->assertSame(24, $provider->for(Size::class)->lines);
    $this->assertSame(24, $provider->for(Size::class)->lines);
    $provider->reset();
    $this->assertSame(25, $provider->for(Size::class)->lines);
    $this->assertSame(2, $lookups);
  }

}
