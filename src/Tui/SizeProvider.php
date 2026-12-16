<?php

namespace Larowlan\Tl\Tui;

use PhpTui\Term\InformationProvider;
use PhpTui\Term\TerminalInformation;
use PhpTui\Term\TerminalInformation\Size;

/**
 * Remembers the size of the terminal until it is told that it changed.
 *
 * The size is needed for every draw, and finding it starts an stty process.
 */
class SizeProvider implements InformationProvider {

  /**
   * The last known size.
   */
  protected ?TerminalInformation $size = NULL;

  /**
   * Whether the size has to be looked up again.
   */
  protected bool $stale = TRUE;

  /**
   * Constructs a new SizeProvider.
   */
  public function __construct(protected readonly InformationProvider $provider) {}

  /**
   * Looks up the size again when it is next needed.
   */
  public function reset(): void {
    $this->stale = TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function for(string $classFqn): ?TerminalInformation {
    if ($classFqn !== Size::class) {
      return $this->provider->for($classFqn);
    }
    if ($this->stale || !$this->size) {
      // This goes first in case the size changes during the lookup.
      $this->stale = FALSE;
      $this->size = $this->provider->for($classFqn);
    }
    return $this->size;
  }

}
