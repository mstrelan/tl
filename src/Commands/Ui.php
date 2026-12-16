<?php

namespace Larowlan\Tl\Commands;

use Larowlan\Tl\Tui\App;
use Larowlan\Tl\Tui\Mode;
use Larowlan\Tl\Tui\SizeProvider;
use Larowlan\Tl\Tui\Theme;
use Larowlan\Tl\Tui\TimeSheet;
use Larowlan\Tl\Tui\TtyReader;
use PhpTui\Term\Actions;
use PhpTui\Term\EventParser;
use PhpTui\Term\EventProvider\SyncTtyEventProvider;
use PhpTui\Term\InformationProvider\SizeFromSttyProvider;
use PhpTui\Term\Terminal;
use PhpTui\Tui\Bridge\PhpTerm\PhpTermBackend;
use PhpTui\Tui\DisplayBuilder;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Interactive terminal UI.
 */
class Ui extends Command {

  /**
   * Constructs a new Ui.
   */
  public function __construct(
    protected readonly TimeSheet $sheet,
    protected readonly LoggerInterface $logger,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure() {
    $this
      ->setName('ui')
      ->setDescription('Opens an interactive screen to track, comment on and send time')
      ->setHelp('Start and stop timers, comment on entries and send them, all from one screen. <comment>Usage:</comment> <info>tl ui</info>');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output) {
    if (!$input->isInteractive() || !stream_isatty(STDIN) || !stream_isatty(STDOUT)) {
      $output->writeln('<error>The ui command needs an interactive terminal.</error>');
      return 1;
    }
    // Anything PHP prints would end up in the middle of the screen.
    set_error_handler(function (int $level, string $message, string $file, int $line) {
      if (error_reporting() & $level & ~(E_DEPRECATED | E_USER_DEPRECATED)) {
        $this->logger->warning(sprintf('%s in %s:%d', $message, $file, $line));
      }
      return TRUE;
    });
    $size = SizeFromSttyProvider::new();
    if (function_exists('pcntl_async_signals')) {
      // Without signals there is no telling when the size changes.
      pcntl_async_signals(TRUE);
      $size = new SizeProvider($size);
      pcntl_signal(SIGWINCH, fn () => $size->reset());
    }
    $terminal = NULL;
    try {
      $terminal = Terminal::new(
        infoProvider: $size,
        eventProvider: new SyncTtyEventProvider(new TtyReader(), EventParser::new()),
      );
      $terminal->enableRawMode();
      $terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide(), Actions::setTitle('tl'));
      $display = DisplayBuilder::default(PhpTermBackend::new($terminal))->build();
      $display->clear();
      $this->loop($terminal, new App($this->sheet, $display, Theme::detect()));
    }
    finally {
      $terminal?->execute(Actions::cursorShow(), Actions::alternateScreenDisable());
      $terminal?->disableRawMode();
      restore_error_handler();
    }
    if ($running = $this->sheet->running()) {
      $output->writeln(sprintf('The timer is still running on <info>%s</info>.', $running->key));
    }
    return 0;
  }

  /**
   * Responds to keys and keeps the clock ticking until the user quits.
   */
  protected function loop(Terminal $terminal, App $app): void {
    if (function_exists('pcntl_async_signals')) {
      foreach ([SIGTERM, SIGHUP, SIGINT] as $signal) {
        pcntl_signal($signal, function () use ($app) {
          $app->running = FALSE;
        });
      }
    }
    $drawn = 0;
    while ($app->running) {
      $changed = FALSE;
      while ($app->running && $event = $terminal->events()->next()) {
        $app->handle($event);
        $changed = TRUE;
      }
      $now = microtime(TRUE);
      $celebrating = $app->mode === Mode::Result && $now - $app->resultTime < 3;
      // Draw as the second changes so that the clock doesn't skip.
      if ($changed || $celebrating && $now - $drawn > 0.06 || (int) $now !== (int) $drawn) {
        $app->draw();
        $drawn = $now;
      }
      if ($app->running && $app->tick()) {
        $drawn = 0;
      }
      usleep(15000);
    }
  }

}
