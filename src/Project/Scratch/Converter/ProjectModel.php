<?php

declare(strict_types=1);

namespace App\Project\Scratch\Converter;

/**
 * What the block converter needs to know about the whole project: sprites, their looks/sounds/variables, and
 * the helper state it asks for along the way (cross-sprite values, backdrop stepping).
 *
 * Every look, sound, variable and list is written in full wherever it is used and tagged with a stable key;
 * XStreamReferences turns all but the first occurrence into back-references.
 */
final class ProjectModel
{
  public const string STAGE = 'stage';

  /** @var array<string, array<string, mixed>> sprite key => Scratch target */
  private array $targets = [];

  /** @var array<string, string> Scratch sprite name => sprite key */
  private array $keys_by_name = [];

  /** @var array<string, string> sprite key => Pocket Code object name */
  private array $names = [];

  /** @var array<string, list<array{name: string, file: string}>> */
  private array $looks = [];

  /** @var array<string, list<array{name: string, file: string, seconds?: float}>> */
  private array $sounds = [];

  /** @var array<string, string> variable/list key => device key UUID */
  private array $device_keys = [];

  /** @var array<string, array{sprite: string, formula: Formula}> program variable name => value source */
  private array $shadows = [];

  private bool $uses_answer = false;

  /** @var list<string> keys that get an on-screen button */
  private array $keys = [];

  /** @var array<string, true> lower-cased broadcast, variable and list names already in use */
  private array $taken = [];

  /** @var array<string, string> lower-cased broadcast message => the one spelling all its bricks use */
  private array $messages = [];

  /** @var array<string, string> helper purpose => its unique name */
  private array $helpers = [];

  /** @var array<string, int> */
  private array $unsupported = [];

  public function __construct(private readonly \DOMDocument $doc)
  {
  }

  /** @param array<string, mixed> $target */
  public function addTarget(string $key, array $target, string $name): void
  {
    $this->targets[$key] = $target;
    $this->names[$key] = $name;
    // Generated key buttons have no Scratch name for blocks to refer to.
    if (!($target['isStage'] ?? false) && !isset($target['scratchKeys']) && !isset($target['scratchKeyToggle'])) {
      $this->keys_by_name[(string) $target['name']] = $key;
    }
  }

  /** @param list<array{name: string, file: string}> $looks */
  public function setLooks(string $key, array $looks): void
  {
    $this->looks[$key] = $looks;
  }

  /** @param list<array{name: string, file: string, seconds?: float}> $sounds */
  public function setSounds(string $key, array $sounds): void
  {
    $this->sounds[$key] = $sounds;
  }

  /**
   * Helper broadcasts, variables and lists share one namespace with the project's own names; record those first.
   *
   * @param list<array<string, mixed>> $targets
   */
  public function reserveNames(array $targets): void
  {
    $reserve = function (mixed $name): void {
      if (\is_scalar($name)) {
        $this->taken[mb_strtolower((string) $name)] = true;
      }
    };
    foreach ($targets as $target) {
      foreach ((array) ($target['broadcasts'] ?? []) as $message) {
        if (\is_scalar($message)) {
          $this->message((string) $message);
        }
      }

      foreach (['variables', 'lists', 'broadcasts'] as $kind) {
        foreach ((array) ($target[$kind] ?? []) as $entry) {
          $reserve(\is_array($entry) ? ($entry[0] ?? null) : $entry);
        }
      }

      foreach ((array) ($target['blocks'] ?? []) as $block) {
        if (!\is_array($block)) {
          continue;
        }

        foreach (['BROADCAST_OPTION', 'VARIABLE', 'LIST'] as $field) {
          $reserve($block['fields'][$field][0] ?? null);
        }

        // Primitives [11 broadcast | 12 variable | 13 list, name, id]: loose top-level blocks or input values.
        foreach ([$block, ...array_map(static fn (mixed $input): mixed => \is_array($input) ? ($input[1] ?? null) : null, (array) ($block['inputs'] ?? []))] as $value) {
          if (\is_array($value) && \in_array($value[0] ?? null, [11, 12, 13], true)) {
            $reserve($value[1] ?? null);
          }
        }
      }
    }
  }

  /** The name of a converter helper (broadcast, variable or list), unique against the project's own names. */
  /** Scratch matches broadcast messages ignoring case, Pocket Code exactly: "start project" must reach "Start Project". */
  public function message(string $name): string
  {
    return $this->messages[mb_strtolower($name)] ??= $name;
  }

  public function helper(string $purpose): string
  {
    if (isset($this->helpers[$purpose])) {
      return $this->helpers[$purpose];
    }

    $base = '__scratch '.$purpose;
    $name = $base;
    for ($n = 2; isset($this->taken[mb_strtolower($name)]); ++$n) {
      $name = $base.' '.$n;
    }

    $this->taken[mb_strtolower($name)] = true;

    return $this->helpers[$purpose] = $name;
  }

  public function isStage(string $key): bool
  {
    return self::STAGE === $key;
  }

  public function objectName(string $key): string
  {
    return $this->names[$key];
  }

  public function spriteObjectName(string $scratch_name): ?string
  {
    $key = $this->keys_by_name[$scratch_name] ?? null;

    return null === $key ? null : $this->objectName($key);
  }

  // ---- looks and sounds ----

  public function lookElement(string $key, int $index): \DOMElement
  {
    $look = $this->looks[$key][$index] ?? throw new ScratchConversionException(sprintf('Missing look at index %d for %s.', $index, $key));
    $element = $this->doc->createElement('look');
    $element->setAttribute(XStreamReferences::KEY, 'look:'.$key.':'.$index);
    $element->setAttribute('fileName', $look['file']);
    $element->setAttribute('name', $look['name']);
    $element->appendChild($this->doc->createElement('isWebRequest', 'false'));
    $element->appendChild($this->doc->createElement('valid', 'true'));

    return $element;
  }

  public function soundElement(string $key, int $index): \DOMElement
  {
    $sound = $this->sounds[$key][$index] ?? throw new ScratchConversionException(sprintf('Missing sound at index %d for %s.', $index, $key));
    $element = $this->doc->createElement('sound');
    $element->setAttribute(XStreamReferences::KEY, 'sound:'.$key.':'.$index);
    $element->setAttribute('fileName', $sound['file']);
    $element->setAttribute('name', $sound['name']);
    $element->appendChild($this->doc->createElement('midiFile', 'false'));

    return $element;
  }

  public function lookCount(string $key): int
  {
    return \count($this->looks[$key] ?? []);
  }

  public function soundCount(string $key): int
  {
    return \count($this->sounds[$key] ?? []);
  }

  public function look(string $key, string $name): ?\DOMElement
  {
    $index = $this->lookIndex($key, $name);

    return null === $index ? null : $this->lookElement($key, $index);
  }

  public function lookIndex(string $key, string $name): ?int
  {
    return self::indexByName($this->looks[$key] ?? [], $name);
  }

  public function backdropLook(string $name): ?\DOMElement
  {
    return $this->look(self::STAGE, $name);
  }

  public function backdropCount(): int
  {
    return max(1, $this->lookCount(self::STAGE));
  }

  public function sound(string $key, string $name): ?\DOMElement
  {
    $index = self::indexByName($this->sounds[$key] ?? [], $name);

    return null === $index ? null : $this->soundElement($key, $index);
  }

  public function soundSeconds(string $key, int $index): float
  {
    return $this->sounds[$key][$index]['seconds'] ?? 0.0;
  }

  // ---- variables and lists ----

  /**
   * The Scratch monitor of a variable: where and how the stage shows it.
   *
   * @return array<string, mixed>|null null if the project never showed the variable
   */
  public function monitor(?string $sprite_key, string $name, ?string $id = null): ?array
  {
    $owner = $this->owner($sprite_key, 'variables', $name, $id);
    $target = $this->targets['program' === $owner ? self::STAGE : $owner] ?? [];

    return array_find($target['scratchMonitors'] ?? [], static fn (array $monitor): bool => $name === ($target['variables'][$monitor['id'] ?? ''][0] ?? null));
  }

  /** The variable that the monitor displays: one with the name and the value, or the variable itself. */
  public function monitorElement(?string $sprite_key, string $name, ?string $id = null): \DOMElement
  {
    $display = $this->monitor($sprite_key, $name, $id)['display'] ?? null;

    return null === $display ? $this->variableElement($sprite_key, $name, $id) : $this->variableElement($sprite_key, $display);
  }

  /**
   * A variable used by a brick. Sprite-local if the sprite owns it (by id, then by name), otherwise global.
   */
  public function variableElement(?string $sprite_key, string $name, ?string $id = null): \DOMElement
  {
    if (null === $sprite_key && $this->helper('answer') === $name) {
      $this->uses_answer = true;
    }

    $owner = $this->owner($sprite_key, 'variables', $name, $id);
    $key = 'var:'.$owner.':'.$name;

    $element = $this->doc->createElement('userVariable');
    $element->setAttribute(XStreamReferences::KEY, $key);
    $element->setAttribute('type', 'UserVariable');
    $element->setAttribute('serialization', 'custom');
    $default = $element->appendChild($this->doc->createElement('userVariable'))->appendChild($this->doc->createElement('default'));
    $default->appendChild($this->doc->createElement('initialIndex', '-1'));
    $default->appendChild($this->doc->createElement('deviceValueKey', $this->deviceKey($key)));
    $default->appendChild($this->doc->createElement('name'))->appendChild($this->doc->createTextNode($name));

    return $element;
  }

  public function listElement(?string $sprite_key, string $name, ?string $id = null): \DOMElement
  {
    $owner = $this->owner($sprite_key, 'lists', $name, $id);
    $key = 'list:'.$owner.':'.$name;

    $element = $this->doc->createElement('userList');
    $element->setAttribute(XStreamReferences::KEY, $key);
    $element->appendChild($this->doc->createElement('deviceListKey', $this->deviceKey($key)));
    $element->appendChild($this->doc->createElement('initialIndex', '-1'));
    $element->appendChild($this->doc->createElement('name'))->appendChild($this->doc->createTextNode($name));

    return $element;
  }

  /** @return list<string> names of the program-wide variables, including the ones the converter adds */
  public function programVariableNames(): array
  {
    $names = array_map(static fn (array $v): string => (string) $v[0], array_values($this->targets[self::STAGE]['variables'] ?? []));
    if ($this->uses_answer) {
      $names[] = $this->helper('answer');
    }

    return array_values(array_unique([...$names, ...array_keys($this->shadows)]));
  }

  /** @param list<string> $keys */
  public function setKeys(array $keys): void
  {
    $this->keys = $keys;
  }

  /** @return list<string> */
  public function keys(): array
  {
    return $this->keys;
  }

  // ---- helper state requested by the block converter ----

  /**
   * Pocket Code formulas can't read another sprite's position, costume or local variables. The owner copies the
   * value into a program variable every frame instead; this returns that variable (null for unknown sprites).
   */
  public function shadowVariable(?string $sprite_name, string $property): ?Formula
  {
    $key = null === $sprite_name ? self::STAGE : ($this->keys_by_name[$sprite_name] ?? null);
    if (null === $key) {
      return null;
    }

    $source = match (strtolower($property)) {
      'x position' => Formula::sensor('OBJECT_X'),
      'y position' => Formula::sensor('OBJECT_Y'),
      'direction' => Formula::sensor('MOTION_DIRECTION'),
      'costume #' => Formula::sensor('OBJECT_LOOK_NUMBER'),
      'costume name' => Formula::sensor('OBJECT_LOOK_NAME'),
      'size' => Formula::sensor('OBJECT_SIZE'),
      'backdrop #' => Formula::sensor('OBJECT_BACKGROUND_NUMBER'),
      'backdrop name' => Formula::sensor('OBJECT_BACKGROUND_NAME'),
      'volume' => Formula::number(100),
      default => self::owns($this->targets[$key]['variables'] ?? [], $property, null) ? Formula::variable($property) : null,
    };
    if (null === $source) {
      return null;
    }

    $name = $this->helper($this->names[$key].' '.$property);
    $this->shadows[$name] = ['sprite' => $key, 'formula' => $source];

    return Formula::variable($name);
  }

  /** @return array<string, array{sprite: string, formula: Formula}> */
  public function shadows(): array
  {
    return $this->shadows;
  }

  /**
   * CloneBrick's objectToClone, naming a sprite. It must stay empty: XStreamReferences fills it with the sprite or
   * makes it a reference to the sprite's object.
   */
  public function cloneTarget(string $sprite_name): ?\DOMElement
  {
    $key = $this->keys_by_name[$sprite_name] ?? null;
    if (null === $key) {
      return null;
    }

    $element = $this->doc->createElement('objectToClone');
    $element->setAttribute(XStreamReferences::KEY, 'object:'.$key);

    return $element;
  }

  public function unsupported(string $opcode): void
  {
    $this->unsupported[$opcode] = ($this->unsupported[$opcode] ?? 0) + 1;
  }

  /** @return array<string, int> */
  public function unsupportedOpcodes(): array
  {
    return $this->unsupported;
  }

  // ---- internals ----

  /** Stage variables and lists are program-wide; a sprite's own ones are local to it. */
  private function owner(?string $sprite_key, string $kind, string $name, ?string $id): string
  {
    if (null === $sprite_key || self::STAGE === $sprite_key || !self::owns($this->targets[$sprite_key][$kind] ?? [], $name, $id)) {
      return 'program';
    }

    return $sprite_key;
  }

  private function deviceKey(string $key): string
  {
    return $this->device_keys[$key] ??= BlockConverter::uuid();
  }

  /** @param array<string, mixed> $entries Scratch variables/lists: id => [name, value] */
  private static function owns(array $entries, string $name, ?string $id): bool
  {
    if (null !== $id && isset($entries[$id])) {
      return true;
    }

    foreach ($entries as $entry) {
      if (\is_array($entry) && ($entry[0] ?? null) === $name) {
        return true;
      }
    }

    return false;
  }

  /** @param list<array{name: string, file: string, ...}> $items */
  private static function indexByName(array $items, string $name): ?int
  {
    foreach ($items as $i => $item) {
      if ($item['name'] === $name) {
        return $i;
      }
    }

    return null;
  }
}
