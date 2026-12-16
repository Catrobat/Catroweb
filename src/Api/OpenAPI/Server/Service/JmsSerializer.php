<?php

namespace OpenAPI\Server\Service;

use JMS\Serializer\EventDispatcher\EventDispatcher;
use JMS\Serializer\EventDispatcher\Events;
use JMS\Serializer\EventDispatcher\ObjectEvent;
use JMS\Serializer\JsonSerializationVisitor;
use JMS\Serializer\Naming\CamelCaseNamingStrategy;
use JMS\Serializer\Naming\SerializedNameAnnotationStrategy;
use JMS\Serializer\Serializer;
use JMS\Serializer\SerializerBuilder;
use JMS\Serializer\Visitor\Factory\XmlDeserializationVisitorFactory;
use OpenAPI\Server\Model\FollowersListResponse;

class JmsSerializer implements SerializerInterface
{
  protected Serializer $serializer;

  public function __construct()
  {
    $namingStrategy = new SerializedNameAnnotationStrategy(new CamelCaseNamingStrategy());
    $this->serializer = SerializerBuilder::create()
      ->setDeserializationVisitor('json', new StrictJsonDeserializationVisitorFactory())
      ->setDeserializationVisitor('xml', new XmlDeserializationVisitorFactory())
      ->setPropertyNamingStrategy($namingStrategy)
      ->configureListeners(static function (EventDispatcher $dispatcher): void {
        $dispatcher->addListener(Events::POST_SERIALIZE, static function (ObjectEvent $event): void {
          $response = $event->getObject();
          $visitor = $event->getVisitor();
          if ($response instanceof FollowersListResponse && null === $response->getNextCursor() && $visitor instanceof JsonSerializationVisitor) {
            $visitor->setData('next_cursor', null);
          }
        }, FollowersListResponse::class, 'json');
      })
      ->build()
    ;
  }

  public function serialize($data, string $format): string
  {
    return $this->serializer->serialize($data, $this->convertFormat($format));
  }

  public function deserialize($data, string $type, string $format)
  {
    if ('string' === $format) {
      return $this->deserializeString($data, $type);
    }

    // If we end up here, let JMS serializer handle the deserialization
    return $this->serializer->deserialize($data, $type, $this->convertFormat($format));
  }

  private function convertFormat(string $format): ?string
  {
    return match ($format) {
      'application/json' => 'json',
      'application/xml' => 'xml',
      default => null,
    };
  }

  private function deserializeString($data, string $type)
  {
    // Figure out if we have an array format
    if (1 === preg_match('/array<(csv|ssv|tsv|pipes),(.*)>/i', $type, $matches)) {
      return $this->deserializeArrayString($matches[1], $matches[2], $data);
    }

    switch ($type) {
      case 'int':
      case 'integer':
        if (is_int($data)) {
          return $data;
        }

        if (is_numeric($data)) {
          return $data + 0;
        }

        break;
      case 'double':
      case 'float':
        if (is_float($data) || is_numeric($data)) {
          return (float) $data;
        }

        break;
      case 'string':
        break;
      case 'boolean':
      case 'bool':
        if (is_bool($data)) {
          return $data;
        }

        if ('true' === strtolower((string) $data)) {
          return true;
        }

        if ('false' === strtolower((string) $data)) {
          return false;
        }

        break;
      case 'DateTime':
      case '\DateTime':
        return is_null($data) ? null : new \DateTime($data);
      default:
        if (!class_exists($type)) {
          throw new \RuntimeException(sprintf('Type %s is unsupported', $type));
        }

        $reflectionClass = new \ReflectionClass($type);
        if (!$reflectionClass->implementsInterface('\BackedENum')) {
          throw new \RuntimeException(sprintf('Type %s is unsupported', $type));
        }

        $enum = $type::tryFrom($data);
        if (!$enum) {
          throw new \RuntimeException(sprintf('Unknown %s value in %s enum', $data, $type));
        }

        return $enum;
    }

    // If we end up here, just return data
    return $data;
  }

  private function deserializeArrayString(string $format, string $type, $data): array
  {
    if (empty($data)) {
      return [];
    }

    // Parse the string using the correct separator
    $data = match ($format) {
      'csv' => explode(',', (string) $data),
      'ssv' => explode(' ', (string) $data),
      'tsv' => explode("\t", (string) $data),
      'pipes' => explode('|', (string) $data),
      default => [],
    };

    // Deserialize each of the array elements
    foreach ($data as $key => $item) {
      $data[$key] = $this->deserializeString($item, $type);
    }

    return $data;
  }
}
