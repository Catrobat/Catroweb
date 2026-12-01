<?php

declare(strict_types=1);

namespace App\System\Commands\Maintenance;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

#[AsCommand(name: 'catrobat:clean:compressed', description: 'Removes all compressed project data.')]
class CleanCompressedProjectsCommand extends Command
{
  private readonly string $compressed_path;

  /**
   * @throws \Exception
   */
  public function __construct(ParameterBagInterface $parameter_bag)
  {
    parent::__construct();
    /** @var string $compressed_path */
    $compressed_path = $parameter_bag->get('catrobat.file.storage.dir');
    $trimmed = rtrim($compressed_path, '/\\');
    if ('' === $trimmed) {
      throw new \Exception('Invalid compressed project storage path given');
    }

    $this->compressed_path = $trimmed.DIRECTORY_SEPARATOR;
  }

  /**
   * @throws \Exception
   */
  #[\Override]
  protected function execute(InputInterface $input, OutputInterface $output): int
  {
    if (!is_dir($this->compressed_path)) {
      return Command::SUCCESS;
    }

    $files = glob($this->compressed_path.'*'); // get all file names
    if (false === $files) {
      return Command::SUCCESS;
    }

    foreach ($files as $file) {
      if (is_file($file) || is_link($file)) {
        @unlink($file);
      }
    }

    return Command::SUCCESS;
  }
}
