<?php

declare(strict_types=1);

namespace App\System\Commands;

use App\System\Commands\Helpers\CommandHelper;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'catrobat:backup:restore', description: 'Restores a borg backup')]
class RestoreBackupCommand extends Command
{
  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    $output->writeln('Restore backup on localhost');

    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:purge', '--force'], [], 'Purging database', $output
    );

    CommandHelper::executeShellCommand(
      ['sh', 'bin/borg_restore_share.sh'], ['timeout' => 86400],
      'Executing borg restore script [timeout = 24h]', $output
    );

    // A project hidden after the backup was taken has its images back in the public folders.
    CommandHelper::executeShellCommand(
      ['bin/console', 'catrobat:sync:hidden-project-images'], ['timeout' => 3600], 'Hiding the images of hidden projects', $output
    );

    $output->writeln('Import finished!');

    return 0;
  }
}
