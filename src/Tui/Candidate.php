<?php

namespace Larowlan\Tl\Tui;

/**
 * A ticket that the timer could be started on.
 */
class Candidate {

  /**
   * Constructs a new Candidate.
   *
   * @param int|string $ticket
   *   Ticket ID, or a key if it has to be looked up.
   * @param string|null $connectorId
   *   Connector ID, or NULL if it has to be looked up.
   * @param string[] $aliases
   *   Aliases.
   * @param string $status
   *   Status, if known.
   */
  public function __construct(
    public readonly int|string $ticket,
    public readonly ?string $connectorId,
    public readonly array $aliases = [],
    public readonly string $status = '',
  ) {}

}
