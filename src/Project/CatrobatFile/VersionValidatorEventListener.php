<?php

declare(strict_types=1);

namespace App\Project\CatrobatFile;

use App\Project\Event\ProjectBeforeInsertEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;

#[AsEventListener(event: ProjectBeforeInsertEvent::class, method: 'onProjectBeforeInsert')]
class VersionValidatorEventListener
{
  final public const string MIN_LANGUAGE_VERSION = '0.92';

  final public const string MIN_ANDROID_PROGRAM_VERSION = '0.7.3';

  final public const string MIN_IOS_PROGRAM_VERSION = '0.1';

  final public const string MIN_WINDOWS_PROGRAM_VERSION = '0.1';

  public function onProjectBeforeInsert(ProjectBeforeInsertEvent $event): void
  {
    if ($event->isRestore()) {
      return;
    }

    $this->validate($event->getExtractedFile()->getProjectXmlProperties());
  }

  public function validate(\SimpleXMLElement $xml): void
  {
    $header = $xml->header;
    if (null === $header) {
      throw new InvalidCatrobatFileException('errors.xml.header_missing', 509);
    }

    if (version_compare((string) $header->catrobatLanguageVersion, self::MIN_LANGUAGE_VERSION, '<')) {
      throw new InvalidCatrobatFileException('errors.languageversion.tooold', 518);
    }

    $version = ltrim((string) $header->applicationVersion, 'v');

    switch ((string) $header->platform) {
      case 'Android':
        if (version_compare($version, self::MIN_ANDROID_PROGRAM_VERSION, '<')) {
          throw new InvalidCatrobatFileException('errors.projectversion.tooold', 519, 'android catrobat version too old');
        }

        break;

      case 'Windows':
        if (version_compare((string) $header->applicationVersion, self::MIN_WINDOWS_PROGRAM_VERSION, '<')) {
          throw new InvalidCatrobatFileException('errors.projectversion.tooold', 519, 'windows catrobat version too old');
        }

        break;

      case 'iOS':
        if (version_compare((string) $header->applicationVersion, self::MIN_IOS_PROGRAM_VERSION, '<')) {
          throw new InvalidCatrobatFileException('errors.projectversion.tooold', 519, 'ios catrobat version too old');
        }

        break;
      default:
        throw new InvalidCatrobatFileException('errors.platform.unsupported', Response::HTTP_INTERNAL_SERVER_ERROR);
    }
  }
}
