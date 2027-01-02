<?php

declare(strict_types=1);

namespace App\Project\Scratch\Converter;

/**
 * Translates the scripts of one Scratch target into Catrobat 1.14 scripts and bricks.
 *
 * Mapping and its semantic differences follow Catroid develop (language 1.14); see
 * docs/architecture/adr-scratch-converter-evaluation.md. Blocks without an equivalent become NoteBricks, so a
 * converted project still loads and shows what was dropped.
 */
final class BlockConverter
{
  /**
   * Untrusted block graphs: bound nesting (each level recurses) and total output. Reporters can be shared, so
   * output grows with every use of a block, not with the number of blocks; count bricks and formula nodes.
   */
  private const int MAX_DEPTH = 200;
  private const int MAX_NODES = 200_000;
  // Text multiplies with sharing too: one 8 KiB string behind 15 levels of shared reporters is 256 MiB of XML.
  private const int MAX_TEXT_BYTES = 16 * 1024 * 1024;

  /** Catroid's PickableDrum names, in Scratch's drum menu order. */
  private const array DRUMS = [
    'SNARE_DRUM', 'BASS_DRUM', 'SIDE_STICK', 'CRASH_CYMBAL', 'OPEN_HI_HAT', 'CLOSED_HI_HAT', 'TAMBOURINE', 'HAND_CLAP', 'CLAVES',
    'WOOD_BLOCK', 'COWBELL', 'TRIANGLE', 'BONGO', 'CONGA', 'CABASA', 'GUIRO', 'VIBRASLAP', 'OPEN_CUICA',
  ];

  /** Catroid's PickableMusicalInstrument names, in Scratch's instrument menu order. */
  private const array INSTRUMENTS = [
    'PIANO', 'ELECTRIC_PIANO', 'ORGAN', 'GUITAR', 'ELECTRIC_GUITAR', 'BASS', 'PIZZICATO', 'CELLO', 'TROMBONE', 'CLARINET', 'SAXOPHONE',
    'FLUTE', 'WOODEN_FLUTE', 'BASSOON', 'CHOIR', 'VIBRAPHONE', 'MUSIC_BOX', 'STEEL_DRUM', 'MARIMBA', 'SYNTH_LEAD', 'SYNTH_PAD',
  ];

  /** Formula nodes that a change of the pen's color writes, for MAX_NODES. */
  private const int PEN_NODES = 100;

  /** @var array<string, array<string, mixed>> */
  private array $blocks = [];

  private string $sprite_key = '';

  private bool $remembers_pen = false;

  /** @var array<string, array{id: string, names: list<string>, ids: list<string>, labels: list<array{0: string, 1: string}>, warp: bool}> */
  private array $procedures = [];

  /** @var array<string, array<string, true>> proccode => names of its inputs that are read letter by letter, see textInputs() */
  private array $text_inputs = [];

  /** @var array<string, string> custom blocks for a sound, drum or instrument picked by a value: Scratch opcode => their proccode */
  private array $picking_blocks = [];

  /** @var list<\DOMElement> scripts of the custom blocks the converter adds to the sprite */
  private array $added_scripts = [];

  /** @var list<string>|null argument names while converting a procedure body */
  private ?array $arguments = null;

  /** converting the body of a "run without screen refresh" custom block */
  private bool $warp = false;

  /** loops around the brick being converted; a normal custom block counts as one, it may run in a loop */
  private int $loops = 0;

  /** @var array<string, true> blocks being converted right now, to reject cycles */
  private array $active = [];

  private int $nodes = 0;

  private int $text_bytes = 0;

  public function __construct(
    private readonly \DOMDocument $doc,
    private readonly ProjectModel $model,
    private readonly float $deadline,
  ) {
  }

  /**
   * @param array<string, mixed> $target
   *
   * @return list<\DOMElement> scripts
   */
  public function convertTarget(array $target, string $sprite_key): array
  {
    $this->blocks = array_filter($target['blocks'] ?? [], is_array(...));
    $this->sprite_key = $sprite_key;
    $this->remembers_pen = !$this->model->isStage($sprite_key) && self::changesPenColor($this->blocks);
    $this->procedures = $this->collectProcedures();
    $this->text_inputs = $this->textInputs();
    $this->picking_blocks = [];
    $this->added_scripts = [];

    $scripts = [];
    foreach ($this->blocks as $block) {
      if (!($block['topLevel'] ?? false) || !isset($block['opcode'])) {
        continue;
      }

      $script = $this->convertHat($block);
      if (null !== $script) {
        $scripts[] = $script;
      }
    }

    return [...$scripts, ...$this->added_scripts];
  }

  /** @return list<\DOMElement> userDefinedBrickList entries for the procedures of the last converted target */
  public function procedureDefinitions(): array
  {
    $definitions = [];
    foreach ($this->procedures as $proccode => $procedure) {
      $definitions[] = $this->brick('UserDefinedBrick', [], [], [
        $this->text('isCallingBrick', 'false'),
        // PHP turns numeric-string keys into ints: a custom block named "123" comes back as 123.
        $this->dataList((string) $proccode),
        $this->text('userDefinedBrickID', $procedure['id']),
      ], formula_list: true);
    }

    return $definitions;
  }

  // ---- scripts ----

  /** @param array<string, mixed> $hat */
  private function convertHat(array $hat): ?\DOMElement
  {
    $body = fn (): array => $this->stack($hat['next'] ?? null);

    switch ($hat['opcode']) {
      case 'event_whenflagclicked':
        return $this->script('BroadcastScript', $body(), [$this->text('receivedMessage', $this->model->helper('green flag'))]);
      case 'event_whenthisspriteclicked':
      case 'event_whenstageclicked':
        return $this->script('WhenScript', $body());
      case 'event_whenbroadcastreceived':
        return $this->script('BroadcastScript', $body(), [$this->text('receivedMessage', $this->model->message($this->field($hat, 'BROADCAST_OPTION')))]);
      case 'control_start_as_clone':
        return $this->script('WhenClonedScript', $body());
      case 'event_whenbackdropswitchesto':
        $look = $this->model->backdropLook($this->field($hat, 'BACKDROP'));

        return null === $look ? null : $this->script('WhenBackgroundChangesScript', $body(), [$look]);
      case 'event_whengreaterthan':
        $sensor = 'timer' === strtolower($this->field($hat, 'WHENGREATERTHANMENU')) ? 'TIMER' : 'LOUDNESS';

        return $this->conditionScript(Formula::op('GREATER_THAN', Formula::sensor($sensor), $this->number($hat, 'VALUE')), $body());
      case 'event_whentouchingobject':
        return $this->conditionScript($this->touching($this->menu($hat, 'TOUCHINGOBJECTMENU')), $body());
      case 'event_whenkeypressed':
        // The on-screen key buttons broadcast this while pressed.
        return $this->script('BroadcastScript', $body(), [$this->text('receivedMessage', $this->model->helper('key '.mb_strtolower($this->field($hat, 'KEY_OPTION'))))]);
      case 'procedures_definition':
        return $this->procedureScript($hat, $body);
      default:
        return null; // loose blocks and reporters lying around in the editor
    }
  }

  /**
   * @param list<\DOMElement> $bricks
   * @param list<\DOMElement> $extra  fields after scriptId
   */
  public function script(string $type, array $bricks, array $extra = []): \DOMElement
  {
    $script = $this->doc->createElement('script');
    $script->setAttribute('type', $type);
    $script->setAttribute('posX', '0.0');
    $script->setAttribute('posY', '0.0');
    $script->appendChild($this->list('brickList', $bricks));
    $script->appendChild($this->text('commentedOut', 'false'));
    $script->appendChild($this->text('scriptId', self::uuid()));
    foreach ($extra as $element) {
      $script->appendChild($element);
    }

    return $script;
  }

  /** @param list<\DOMElement> $bricks */
  private function conditionScript(Formula $condition, array $bricks): \DOMElement
  {
    $started = Formula::op('EQUAL', Formula::variable($this->model->helper('started')), Formula::number(1));
    $map = $this->doc->createElement('formulaMap');
    $map->appendChild(Formula::op('LOGICAL_AND', $started, $condition)->toElement($this->doc, 'formula', ['category' => 'IF_CONDITION']));

    return $this->script('WhenConditionScript', $bricks, [$map]);
  }

  /** @param array<string, mixed> $hat */
  private function procedureScript(array $hat, \Closure $body): ?\DOMElement
  {
    $prototype = $this->blocks[$this->inputBlockId($hat, 'custom_block') ?? ''] ?? null;
    $procedure = $this->procedures[$prototype['mutation']['proccode'] ?? ''] ?? null;
    if (null === $procedure) {
      return null;
    }

    $this->arguments = $procedure['names'];
    $this->warp = $procedure['warp'];
    $this->loops = $procedure['warp'] ? 0 : 1;
    $bricks = $body();
    $this->arguments = null;
    $this->warp = false;
    $this->loops = 0;

    return $this->definition($procedure['id'], $bricks, $procedure['warp']);
  }

  /** @param list<\DOMElement> $bricks */
  private function definition(string $id, array $bricks, bool $warp = false): \DOMElement
  {
    return $this->script('UserDefinedScript', $bricks, [
      $this->text('screenRefresh', $warp ? 'false' : 'true'),
      $this->text('userDefinedBrickID', $id),
      $this->list('userDefinedBrickInputs', []),
    ]);
  }

  // ---- bricks ----

  /** @return list<\DOMElement> */
  private function stack(mixed $id): array
  {
    $bricks = [];
    $seen = [];
    while (\is_string($id) && isset($this->blocks[$id])) {
      if (isset($seen[$id])) {
        throw new ScratchConversionException('The Scratch project contains a script that runs into itself.');
      }

      $seen[$id] = true;
      foreach ($this->guarded($id, fn (): array => $this->convertBlock($this->blocks[$id])) as $brick) {
        $bricks[] = $brick;
      }

      $id = $this->blocks[$id]['next'] ?? null;
    }

    return $bricks;
  }

  /**
   * Runs $convert for block $id, rejecting cycles, too deep nesting and too much output.
   *
   * @template T
   *
   * @param \Closure(): T $convert
   *
   * @return T
   */
  private function guarded(string $id, \Closure $convert): mixed
  {
    if (isset($this->active[$id])) {
      throw new ScratchConversionException('The Scratch project contains a block that contains itself.');
    }

    if (\count($this->active) >= self::MAX_DEPTH) {
      throw new ScratchConversionException('The Scratch project is too large or too deeply nested to convert.');
    }

    $this->spend(self::textBytes($this->blocks[$id] ?? []));
    $this->active[$id] = true;
    try {
      return $convert();
    } finally {
      unset($this->active[$id]);
    }
  }

  /** @param int $text_bytes text this step writes into the project: its fields, literals and messages */
  private function spend(int $text_bytes = 0): void
  {
    $this->text_bytes += $text_bytes;
    if (++$this->nodes > self::MAX_NODES || $this->text_bytes > self::MAX_TEXT_BYTES || (0 === $this->nodes % 1024 && microtime(true) > $this->deadline)) {
      throw new ScratchConversionException('The Scratch project is too large or too deeply nested to convert.');
    }
  }

  /**
   * @param array<string, mixed> $b
   *
   * @return list<\DOMElement>
   */
  private function convertBlock(array $b): array
  {
    $opcode = (string) $b['opcode'];
    $sub = fn (string $name = 'SUBSTACK'): array => $this->stack($this->inputBlockId($b, $name));

    switch ($opcode) {
      // motion
      case 'motion_movesteps': return [$this->brick('MoveNStepsBrick', ['STEPS' => $this->number($b, 'STEPS')])];
      case 'motion_turnright': return [$this->brick('TurnRightBrick', ['TURN_RIGHT_DEGREES' => $this->number($b, 'DEGREES')])];
      case 'motion_turnleft': return [$this->brick('TurnLeftBrick', ['TURN_LEFT_DEGREES' => $this->number($b, 'DEGREES')])];
      case 'motion_gotoxy': return [$this->brick('PlaceAtBrick', ['X_POSITION' => $this->number($b, 'X'), 'Y_POSITION' => $this->number($b, 'Y')])];
      case 'motion_goto':
        [$x, $y] = $this->targetPosition($this->menu($b, 'TO'));

        return [$this->brick('PlaceAtBrick', ['X_POSITION' => $x, 'Y_POSITION' => $y])];
      case 'motion_glidesecstoxy':
        return [$this->brick('GlideToBrick', ['DURATION_IN_SECONDS' => $this->number($b, 'SECS'), 'X_DESTINATION' => $this->number($b, 'X'), 'Y_DESTINATION' => $this->number($b, 'Y')])];
      case 'motion_glideto':
        [$x, $y] = $this->targetPosition($this->menu($b, 'TO'));

        return [$this->brick('GlideToBrick', ['DURATION_IN_SECONDS' => $this->number($b, 'SECS'), 'X_DESTINATION' => $x, 'Y_DESTINATION' => $y])];
      case 'motion_pointindirection': return [$this->brick('PointInDirectionBrick', ['DEGREES' => $this->number($b, 'DIRECTION')])];
      case 'motion_pointtowards':
        $towards = $this->menu($b, 'TOWARDS');
        if ('_random_' === $towards) {
          return [$this->brick('PointInDirectionBrick', ['DEGREES' => Formula::fn('RAND', Formula::number(-180), Formula::number(180))])];
        }

        [$x, $y] = $this->targetPosition($towards);

        return [$this->brick('PointInDirectionBrick', ['DEGREES' => Formula::fn('ARCTAN2',
          Formula::op('MINUS', $x, Formula::sensor('OBJECT_X')),
          Formula::op('MINUS', $y, Formula::sensor('OBJECT_Y')))])];
      case 'motion_changexby': return [$this->brick('ChangeXByNBrick', ['X_POSITION_CHANGE' => $this->number($b, 'DX')])];
      case 'motion_setx': return [$this->brick('SetXBrick', ['X_POSITION' => $this->number($b, 'X')])];
      case 'motion_changeyby': return [$this->brick('ChangeYByNBrick', ['Y_POSITION_CHANGE' => $this->number($b, 'DY')])];
      case 'motion_sety': return [$this->brick('SetYBrick', ['Y_POSITION' => $this->number($b, 'Y')])];
      case 'motion_ifonedgebounce': return [$this->brick('IfOnEdgeBounceBrick')];
      case 'motion_setrotationstyle':
        $style = ['left-right' => '0', 'all around' => '1', "don't rotate" => '2'][strtolower($this->field($b, 'STYLE'))] ?? '1';

        return [$this->brick('SetRotationStyleBrick', [], [], [$this->text('selection', $style)])];

        // looks
      case 'looks_say': return [$this->brick('SayBubbleBrick', ['STRING' => $this->textInput($b, 'MESSAGE')])];
      case 'looks_sayforsecs': return [$this->brick('SayForBubbleBrick', ['STRING' => $this->textInput($b, 'MESSAGE'), 'DURATION_IN_SECONDS' => $this->number($b, 'SECS')])];
      case 'looks_think': return [$this->brick('ThinkBubbleBrick', ['STRING' => $this->textInput($b, 'MESSAGE')])];
      case 'looks_thinkforsecs': return [$this->brick('ThinkForBubbleBrick', ['STRING' => $this->textInput($b, 'MESSAGE'), 'DURATION_IN_SECONDS' => $this->number($b, 'SECS')])];
      case 'looks_switchcostumeto':
        $name = $this->menu($b, 'COSTUME');
        $index = null === $name ? null : $this->model->lookIndex($this->sprite_key, $name);
        if (null !== $index) {
          // Catroid copies a clone's named look references by checksum. Different Scratch costumes can have
          // identical pixels (e.g. the up/down frames of an animation), so preserve their identity by index.
          return [$this->brick('SetLookByIndexBrick', ['LOOK_INDEX' => Formula::number($index + 1)])];
        }

        // A name that is no costume: Scratch reads it as a number, or does nothing.
        if (null !== $name) {
          return match (true) {
            is_numeric($name) => [$this->brick('SetLookByIndexBrick', ['LOOK_INDEX' => self::wrapped(Formula::number((float) $name), $this->model->lookCount($this->sprite_key))])],
            'next costume' === strtolower($name) => [$this->brick('NextLookBrick')],
            'previous costume' === strtolower($name) => [$this->brick('PreviousLookBrick')],
            default => [$this->note('switch to missing costume "'.$name.'"')],
          };
        }

        return [$this->brick('SetLookByIndexBrick', ['LOOK_INDEX' => self::byNameOrNumber($this->formulaOfInput($b, 'COSTUME', 'number'), $this->model->helper('costume names'), $this->model->lookCount($this->sprite_key))])];
      case 'looks_nextcostume': return [$this->brick('NextLookBrick')];
      case 'looks_switchbackdropto':
      case 'looks_nextbackdrop':
        return $this->switchBackdrop('looks_nextbackdrop' === $opcode ? 'next backdrop' : $this->menu($b, 'BACKDROP'), $b, false);
      case 'looks_switchbackdroptoandwait':
        return $this->switchBackdrop($this->menu($b, 'BACKDROP'), $b, true);
      case 'looks_seteffectto':
      case 'looks_changeeffectby':
        return $this->effect($b, 'looks_seteffectto' === $opcode);
      case 'looks_cleargraphiceffects': return [$this->brick('ClearGraphicEffectBrick')];
      case 'looks_changesizeby': return [$this->brick('ChangeSizeByNBrick', ['SIZE_CHANGE' => $this->number($b, 'CHANGE')])];
      case 'looks_setsizeto': return [$this->brick('SetSizeToBrick', ['SIZE' => $this->number($b, 'SIZE')])];
      case 'looks_show': return [$this->brick('ShowBrick')];
      case 'looks_hide': return [$this->brick('HideBrick')];
      case 'looks_gotofrontback':
        return 'front' === strtolower($this->field($b, 'FRONT_BACK'))
          ? [$this->brick('ComeToFrontBrick')]
          : [$this->brick('GoNStepsBackBrick', ['STEPS' => Formula::number(100000)])];
      case 'looks_goforwardbackwardlayers':
        $steps = $this->number($b, 'NUM');

        return [$this->brick('GoNStepsBackBrick', ['STEPS' => 'forward' === strtolower($this->field($b, 'FORWARD_BACKWARD')) ? Formula::unary('MINUS', $steps) : $steps])];

        // sound
      case 'sound_play':
      case 'sound_playuntildone':
        return [$this->playSound($b, $opcode)];
      case 'sound_stopallsounds': return [$this->brick('StopAllSoundsBrick')];
      case 'sound_setvolumeto': return [$this->brick('SetVolumeToBrick', ['VOLUME' => $this->number($b, 'VOLUME')])];
      case 'sound_changevolumeby': return [$this->brick('ChangeVolumeByNBrick', ['VOLUME_CHANGE' => $this->number($b, 'VOLUME')])];
        // music extension; Scratch numbers drums and instruments from 1
      case 'music_playNoteForBeats': return [$this->brick('PlayNoteForBeatsBrick', ['NOTE_TO_PLAY' => $this->number($b, 'NOTE'), 'BEATS_TO_PLAY_NOTE' => $this->number($b, 'BEATS')])];
      case 'music_restForBeats': return [$this->brick('PauseForBeatsBrick', ['BEATS_TO_PAUSE' => $this->number($b, 'BEATS')])];
      case 'music_setTempo': return [$this->brick('SetTempoBrick', ['TEMPO' => $this->number($b, 'TEMPO')])];
      case 'music_changeTempo': return [$this->brick('ChangeTempoByNBrick', ['TEMPO_CHANGE' => $this->number($b, 'TEMPO')])];
      case 'music_playDrumForBeats':
        return [$this->pickByNumber($b, 'DRUM', self::DRUMS, 'play drum %s for %s beats', ['beats' => $this->number($b, 'BEATS')],
          fn (string $drum, array $values): \DOMElement => $this->brick('PlayDrumForBeatsBrick', ['PLAY_DRUM' => $values['beats']], [], [$this->text('drumSelection', $drum)]))];
      case 'music_setInstrument':
        return [$this->pickByNumber($b, 'INSTRUMENT', self::INSTRUMENTS, 'set instrument to %s', [],
          fn (string $instrument): \DOMElement => $this->brick('SetInstrumentBrick', [], [], [$this->text('instrumentSelection', $instrument)]))];
        // events
      case 'event_broadcast':
      case 'event_broadcastandwait':
        $message = $this->broadcastName($b);
        if (null === $message) {
          return [$this->note('broadcast with a computed name is not supported')];
        }

        return [$this->brick('event_broadcast' === $opcode ? 'BroadcastBrick' : 'BroadcastWaitBrick', [], [], [$this->text('broadcastMessage', $this->model->message($message))])];

        // control
      case 'control_wait': return [$this->brick('WaitBrick', ['TIME_TO_WAIT_IN_SECONDS' => $this->number($b, 'DURATION')])];
      case 'control_repeat': return [$this->brick('RepeatBrick', ['TIMES_TO_REPEAT' => $this->number($b, 'TIMES')->rounded()], [$this->list('loopBricks', $this->loopBody($sub, counted: true))])];
      case 'control_forever': return [$this->brick('ForeverBrick', [], [$this->list('loopBricks', $this->loopBody($sub))])];
      case 'control_if': return [$this->brick('IfThenLogicBeginBrick', ['IF_CONDITION' => $this->condition($b, 'CONDITION')], [$this->list('ifBranchBricks', $sub())])];
      case 'control_if_else':
        return [$this->brick('IfLogicBeginBrick', ['IF_CONDITION' => $this->condition($b, 'CONDITION')], [
          $this->list('elseBranchBricks', $sub('SUBSTACK2')),
          $this->list('ifBranchBricks', $sub()),
        ])];
      case 'control_wait_until': return [$this->brick('WaitUntilBrick', ['IF_CONDITION' => $this->condition($b, 'CONDITION')])];
      case 'control_repeat_until': return [$this->brick('RepeatUntilBrick', ['REPEAT_UNTIL_CONDITION' => $this->condition($b, 'CONDITION')], [$this->list('loopBricks', $this->loopBody($sub))])];
      case 'control_while': return [$this->brick('RepeatUntilBrick', ['REPEAT_UNTIL_CONDITION' => Formula::unary('LOGICAL_NOT', $this->condition($b, 'CONDITION'))], [$this->list('loopBricks', $this->loopBody($sub))])];
      case 'control_stop':
        $option = strtolower($this->field($b, 'STOP_OPTION'));
        $selection = 'all' === $option ? '1' : ('this script' === $option ? '0' : '2');
        $stop = $this->brick('StopScriptBrick', [], [], [$this->text('spinnerSelection', $selection)]);

        // "Other scripts in sprite" also stops the generated helper loops; they restart on this broadcast.
        return '2' === $selection ? [$stop, $this->brick('BroadcastBrick', [], [], [$this->text('broadcastMessage', $this->model->helper('restart helpers'))])] : [$stop];
      case 'control_create_clone_of':
        $of = $this->menu($b, 'CLONE_OPTION');
        if (null === $of || '_myself_' === $of) {
          return [$this->brick('CloneBrick')];
        }

        $target = $this->model->cloneTarget($of);

        return [null === $target ? $this->note('create clone of an unknown sprite') : $this->brick('CloneBrick', [], [], [$target])];
      case 'control_delete_this_clone': return [$this->brick('DeleteThisCloneBrick')];
        // sensing
      case 'sensing_askandwait':
        return [$this->brick('AskBrick', ['ASK_QUESTION' => $this->textInput($b, 'QUESTION')], [], [$this->model->variableElement(null, $this->model->helper('answer'))])];
      case 'sensing_resettimer': return [$this->brick('ResetTimerBrick')];
        // data
      case 'data_setvariableto': return [$this->brick('SetVariableBrick', ['VARIABLE' => $this->textInput($b, 'VALUE')], [], [$this->variable($b)])];
      case 'data_changevariableby':
        // Catroid's ChangeVariableBrick skips variables that hold text, such as "0" after a set; PLUS reads numeric text.
        // Scratch counts other text as 0 where PLUS gives NaN: var = var + 0 holds only for numbers.
        // ponytail: the text "NaN" still gives NaN, Catroid's EQUAL treats NaN as equal to itself.
        $variable = Formula::variable($this->field($b, 'VARIABLE'));
        $current = Formula::fn('IF_THEN_ELSE', Formula::op('EQUAL', $variable, Formula::op('PLUS', $variable, Formula::number(0))), $variable, Formula::number(0));
        $sum = Formula::op('PLUS', $current, $this->number($b, 'VALUE'));

        return [$this->brick('SetVariableBrick', ['VARIABLE' => $sum], [], [$this->variable($b)])];
      case 'data_showvariable':
        return [$this->brick('ShowTextBrick', ['X_POSITION' => Formula::number(-220), 'Y_POSITION' => Formula::number(160)], [], [$this->monitor($b)])];
      case 'data_hidevariable': return [$this->brick('HideTextBrick', [], [], [$this->monitor($b)])];
      case 'data_addtolist': return [$this->brick('AddItemToUserListBrick', ['LIST_ADD_ITEM' => $this->textInput($b, 'ITEM')], [], [$this->userList($b)])];
      case 'data_deleteoflist':
        $index = $this->listIndex($b, 'INDEX');

        return null === $index
          ? [$this->brick('ClearUserListBrick', [], [], [$this->userList($b)], formula_list: true)]
          : [$this->brick('DeleteItemOfUserListBrick', ['LIST_DELETE_ITEM' => $index], [], [$this->userList($b)])];
      case 'data_deletealloflist': return [$this->brick('ClearUserListBrick', [], [], [$this->userList($b)], formula_list: true)];
      case 'data_insertatlist':
        return [$this->brick('InsertItemIntoUserListBrick', [
          'INSERT_ITEM_INTO_USERLIST_VALUE' => $this->textInput($b, 'ITEM'),
          'INSERT_ITEM_INTO_USERLIST_INDEX' => $this->listIndex($b, 'INDEX', true) ?? Formula::number(1),
        ], [], [$this->userList($b)])];
      case 'data_replaceitemoflist':
        return [$this->brick('ReplaceItemInUserListBrick', [
          'REPLACE_ITEM_IN_USERLIST_VALUE' => $this->textInput($b, 'ITEM'),
          'REPLACE_ITEM_IN_USERLIST_INDEX' => $this->listIndex($b, 'INDEX') ?? Formula::number(1),
        ], [], [$this->userList($b)])];

        // pen
      case 'pen_clear': return [$this->brick('ClearBackgroundBrick')];
      case 'pen_stamp': return [$this->brick('StampBrick')];
      case 'pen_penDown': return [$this->brick('PenDownBrick')];
      case 'pen_penUp': return [$this->brick('PenUpBrick')];
      case 'pen_setPenSizeTo': return [$this->brick('SetPenSizeBrick', ['PEN_SIZE' => $this->number($b, 'SIZE')])];
      case 'pen_setPenColorParamTo':
      case 'pen_changePenColorParamBy':
        return $this->penColorParam($b, $opcode);
      case 'pen_setPenColorToColor':
        $color = $this->literalOf($b, 'COLOR');
        if (null === $color || 1 !== preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})/i', $color, $rgb)) {
          return [$this->note('pen color from a computed value is not supported')];
        }

        return [...$this->rememberPenColor(hexdec($rgb[1]), hexdec($rgb[2]), hexdec($rgb[3])), $this->brick('SetPenColorBrick', [
          'PEN_COLOR_RED' => Formula::number(hexdec($rgb[1])),
          'PEN_COLOR_GREEN' => Formula::number(hexdec($rgb[2])),
          'PEN_COLOR_BLUE' => Formula::number(hexdec($rgb[3])),
        ])];

        // custom blocks
      case 'procedures_call':
        return [$this->procedureCall($b)];

      default:
        $this->model->unsupported($opcode);

        return [$this->note($opcode.' is not supported in Pocket Code')];
    }
  }

  /**
   * @param list<\DOMElement>      $children nested brick lists, after formulaList
   * @param list<\DOMElement>      $fields   subclass fields, after the nested lists
   * @param array<string, Formula> $formulas
   */
  public function brick(string $type, array $formulas = [], array $children = [], array $fields = [], ?bool $formula_list = null): \DOMElement
  {
    $brick = $this->doc->createElement('brick');
    $brick->setAttribute('type', $type);
    $brick->appendChild($this->text('brickId', self::uuid()));
    $brick->appendChild($this->text('commentedOut', 'false'));
    if ($formula_list ?? [] !== $formulas) {
      $list = $this->doc->createElement('formulaList');
      foreach ($formulas as $category => $formula) {
        $list->appendChild($formula->toElement($this->doc, 'formula', ['category' => $category]));
      }

      $brick->appendChild($list);
    }

    foreach ([...$children, ...$fields] as $element) {
      $brick->appendChild($element);
    }

    return $brick;
  }

  public function note(string $text): \DOMElement
  {
    return $this->brick('NoteBrick', ['NOTE' => Formula::string('[Scratch] '.$text)]);
  }

  /**
   * Scratch ends each pass of a loop with a frame (30 per second) as soon as anything on stage changed, which in a
   * game is every frame. Catroid holds a pass for 0.02 s, and only in loops with motion or look bricks
   * (LoopUtil.checkLoopBrickForLoopDelay), so game loops that only compute variables ran hundreds of passes a
   * second. Waiting for the next frame at the end of each pass restores Scratch's pace.
   * Not in "run without screen refresh" blocks, which never yield, and not when the body itself waits. A counted
   * loop that changes nothing visible, right in a script, is set-up (filling lists, counters), which Scratch runs at
   * once as long as nothing else moves; inside another loop it is game logic like any other ("repeat 20: change
   * bounce by 4" is a bouncing ball), so it yields.
   * ponytail: a block without screen refresh that calls a normal one makes the callee's loops yield in Catroid, not
   * in Scratch; telling needs the call graph. A broadcast that a game loop sends sets up again at once.
   *
   * @param \Closure(): list<\DOMElement> $convert the body
   *
   * @return list<\DOMElement>
   */
  private function loopBody(\Closure $convert, bool $counted = false): array
  {
    ++$this->loops;
    try {
      $body = $convert();
    } finally {
      --$this->loops;
    }

    if ($this->warp || [] !== array_filter($body, $this->waits(...)) || ($counted && 0 === $this->loops && !self::changesStage($body))) {
      return $body;
    }

    return [...$body, $this->brick('WaitBrick', ['TIME_TO_WAIT_IN_SECONDS' => self::untilNextFrame()])];
  }

  /**
   * Seconds to the next tick of a 30 per second clock on the timer: every loop resumes on the same tick, as Scratch
   * runs all scripts once per frame, and the time the pass itself took counts towards it. A plain wait of a frame
   * came on top of the pass and ran heavy loops a fifth slower than Scratch.
   * The timer is the wall clock, which Catroid's scripts trail by up to a frame (it runs a frame's worth of bricks at
   * once), so one more display frame (1/60 s) lands the wait just after the tick instead of before it, where the
   * next pass would aim at the same tick again: measured 30 passes a second with it, 52 without.
   * Not with MOD, which Catroid computes by repeated subtraction: frame * (floor(timer / frame) + 1) - timer + 1/60.
   * ponytail: "reset timer" shifts the clock, which only moves the ticks.
   */
  private static function untilNextFrame(): Formula
  {
    $frame = Formula::number(round(1 / 30, 4));
    $timer = Formula::sensor('TIMER');
    $tick = Formula::op('MULT', $frame, Formula::op('PLUS', Formula::fn('FLOOR', Formula::op('DIVIDE', $timer, $frame)), Formula::number(1)));

    return Formula::op('PLUS', Formula::op('MINUS', $tick, $timer), Formula::number(round(1 / 60, 4)));
  }

  /** A brick that, run in every pass, takes time; Scratch's "wait 0" only yields, like the end of the pass. */
  private function waits(\DOMElement $brick): bool
  {
    $type = $brick->getAttribute('type');
    if ('UserDefinedBrick' === $type) {
      $id = self::childText($brick, 'userDefinedBrickID');

      return array_any(['sound_playuntildone', 'music_playDrumForBeats'], fn (string $opcode): bool => isset($this->picking_blocks[$opcode])
        && $this->procedures[$this->picking_blocks[$opcode]]['id'] === $id);
    }

    if ('WaitBrick' === $type) {
      $time = $brick->getElementsByTagName('formula')->item(0);

      return !($time instanceof \DOMElement && 'NUMBER' === self::childText($time, 'type') && 0.0 === (float) self::childText($time, 'value'));
    }

    return \in_array($type, ['WaitUntilBrick', 'GlideToBrick', 'SayForBubbleBrick', 'ThinkForBubbleBrick', 'AskBrick', 'PlayNoteForBeatsBrick',
      'PauseForBeatsBrick', 'PlayDrumForBeatsBrick', 'BroadcastWaitBrick', 'PlaySoundAndWaitBrick', 'SetBackgroundAndWaitBrick',
      'SetBackgroundByIndexAndWaitBrick'], true);
  }

  /** @param list<\DOMElement> $bricks */
  private static function changesStage(array $bricks): bool
  {
    $quiet = ['SetVariableBrick', 'ChangeVariableBrick', 'AddItemToUserListBrick', 'DeleteItemOfUserListBrick', 'ClearUserListBrick',
      'InsertItemIntoUserListBrick', 'ReplaceItemInUserListBrick', 'IfThenLogicBeginBrick', 'IfLogicBeginBrick', 'RepeatBrick',
      'RepeatUntilBrick', 'ForeverBrick', 'WaitBrick', 'NoteBrick', 'ResetTimerBrick', 'StopScriptBrick'];
    foreach ($bricks as $brick) {
      foreach ([$brick, ...$brick->getElementsByTagName('brick')] as $inner) {
        if (!\in_array($inner->getAttribute('type'), $quiet, true)) {
          return true;
        }
      }
    }

    return false;
  }

  private static function childText(\DOMElement $element, string $name): ?string
  {
    foreach ($element->childNodes as $child) {
      if ($child instanceof \DOMElement && $name === $child->tagName) {
        return $child->textContent;
      }
    }

    return null;
  }

  /** @return list<\DOMElement> */
  private function switchBackdrop(?string $name, array $b, bool $wait): array
  {
    $count = $this->model->backdropCount();
    $lower = strtolower((string) $name);
    if ('next backdrop' === $lower || 'previous backdrop' === $lower) {
      if ($this->model->isStage($this->sprite_key)) {
        return [$this->brick('next backdrop' === $lower ? 'NextLookBrick' : 'PreviousLookBrick')];
      }

      $message = $this->model->helper($lower);

      return [$this->brick($wait ? 'BroadcastWaitBrick' : 'BroadcastBrick', [], [], [$this->text('broadcastMessage', $message)])];
    }

    $type = $wait ? 'SetBackgroundByIndexAndWaitBrick' : 'SetBackgroundByIndexBrick';
    $category = $wait ? 'BACKGROUND_WAIT_INDEX' : 'BACKGROUND_INDEX';
    if ('random backdrop' === $lower) {
      return [$this->brick($type, [$category => Formula::fn('RAND', Formula::number(1), Formula::number($count))])];
    }

    $look = null === $name ? null : $this->model->backdropLook($name);
    if (null !== $look) {
      return [$this->brick($wait ? 'SetBackgroundAndWaitBrick' : 'SetBackgroundBrick', [], [], [$look])];
    }

    // A name that is no backdrop: Scratch reads it as a number, or stays on the current one and fires its scripts again.
    if (null !== $name) {
      return [$this->brick($type, [$category => is_numeric($name) ? self::wrapped(Formula::number((float) $name), $count) : Formula::sensor('OBJECT_BACKGROUND_NUMBER')])];
    }

    return [$this->brick($type, [$category => self::byNameOrNumber($this->formulaOfInput($b, 'BACKDROP', 'number'), $this->model->helper('backdrop names'), $count)])];
  }

  /** @return list<\DOMElement> */
  private function effect(array $b, bool $set): array
  {
    $effect = strtolower($this->field($b, 'EFFECT'));
    $value = $this->number($b, $set ? 'VALUE' : 'CHANGE');

    return match ($effect) {
      'color' => [$set ? $this->brick('SetColorBrick', ['COLOR' => $value]) : $this->brick('ChangeColorByNBrick', ['COLOR_CHANGE' => $value])],
      'ghost' => [$set ? $this->brick('SetTransparencyBrick', ['TRANSPARENCY' => $value]) : $this->brick('ChangeTransparencyByNBrick', ['TRANSPARENCY_CHANGE' => $value])],
      'brightness' => [$set
        ? $this->brick('SetBrightnessBrick', ['BRIGHTNESS' => Formula::op('PLUS', $value, Formula::number(100))])
        : $this->brick('ChangeBrightnessByNBrick', ['BRIGHTNESS_CHANGE' => $value])],
      default => [$this->note('graphic effect "'.$effect.'" is not supported')],
    };
  }

  /**
   * Whether these blocks set or change one part of the pen's color, so their sprite has to remember the color.
   *
   * @param array<mixed> $blocks
   */
  public static function changesPenColor(array $blocks): bool
  {
    return array_any($blocks, static fn (mixed $block): bool => \is_array($block) && \in_array($block['opcode'] ?? null, ['pen_setPenColorParamTo', 'pen_changePenColorParamBy'], true));
  }

  private function penValue(string $name): Formula
  {
    return Formula::variable($this->model->helper('pen '.$name));
  }

  private function setPenValue(string $name, Formula $value): \DOMElement
  {
    return $this->brick('SetVariableBrick', ['VARIABLE' => $value], [], [$this->model->variableElement($this->sprite_key, $this->model->helper('pen '.$name))]);
  }

  /**
   * Pocket Code can only set the pen to a red, green and blue. For "change pen color by 10" the sprite remembers the
   * pen's color, saturation and brightness (0 to 100, as in Scratch) and works out the red, green and blue from them.
   *
   * @return list<\DOMElement>
   */
  private function penColorParam(array $b, string $opcode): array
  {
    $param = strtolower((string) $this->literalOf($b, 'COLOR_PARAM'));
    if (!\in_array($param, ['color', 'saturation', 'brightness'], true) || $this->model->isStage($this->sprite_key)) {
      $this->model->unsupported($opcode);

      return [$this->note($opcode.' '.$param.' is not supported in Pocket Code')];
    }

    for ($i = 0; $i < self::PEN_NODES; ++$i) {
      $this->spend();
    }

    $value = $this->number($b, 'VALUE');
    $value = 'pen_changePenColorParamBy' === $opcode ? Formula::op('PLUS', $this->penValue($param), $value) : $value;
    if ('color' !== $param) {
      return [$this->setPenValue($param, self::clamped($value, 0, 100)), $this->brick('SetPenColorBrick', $this->penRgb())];
    }

    // Wrapping needs the value twice, so it is stored first: a random number must be drawn only once.
    // Scratch wraps after 101, not 100: MathUtil.wrapClamp counts both ends.
    $color = $this->penValue('color');
    $turns = Formula::fn('FLOOR', Formula::op('DIVIDE', $color, Formula::number(101)));

    return [
      $this->setPenValue('color', $value),
      $this->setPenValue('color', Formula::op('MINUS', $color, Formula::op('MULT', Formula::number(101), $turns))),
      $this->brick('SetPenColorBrick', $this->penRgb()),
    ];
  }

  /**
   * HSV to RGB without "if"s: around the color wheel, each of red, green and blue rises, stays and falls along a
   * straight line. Pocket Code cuts the decimals off, like Scratch: 255.001 keeps a 2 from becoming 1.9999 and then 1.
   *
   * @return array<string, Formula>
   */
  private function penRgb(): array
  {
    $sixths = Formula::op('MULT', $this->penValue('color'), Formula::number(0.06)); // of the wheel, 0 to 6.06
    $from = static fn (int $peak): Formula => Formula::fn('ABS', Formula::op('MINUS', $sixths, Formula::number($peak)));
    $channel = fn (Formula $line): Formula => Formula::op('DIVIDE', Formula::op('MULT', Formula::op('MULT',
      $this->penValue('brightness'),
      Formula::op('MINUS', Formula::number(100), Formula::op('MULT', $this->penValue('saturation'), Formula::op('MINUS', Formula::number(1), self::clamped($line, 0, 1))))),
      Formula::number(255.001)), Formula::number(10000));

    return [
      'PEN_COLOR_RED' => $channel(Formula::op('MINUS', $from(3), Formula::number(1))),
      // Past 6 the wheel starts again, where only green rises.
      'PEN_COLOR_GREEN' => $channel(Formula::fn('MAX', Formula::op('MINUS', Formula::number(2), $from(2)), Formula::op('MINUS', $sixths, Formula::number(6)))),
      'PEN_COLOR_BLUE' => $channel(Formula::op('MINUS', Formula::number(2), $from(4))),
    ];
  }

  /**
   * "Set pen color to" a fixed color, for the "change pen color by" that may follow.
   *
   * @return list<\DOMElement>
   */
  private function rememberPenColor(float|int $red, float|int $green, float|int $blue): array
  {
    if (!$this->remembers_pen) {
      return [];
    }

    $max = max($red, $green, $blue);
    $range = $max - min($red, $green, $blue);
    $sixths = match (true) {
      0 === $range => 0,
      $max === $red => ($green - $blue) / $range + ($green < $blue ? 6 : 0),
      $max === $green => ($blue - $red) / $range + 2,
      default => ($red - $green) / $range + 4,
    };

    return [
      $this->setPenValue('color', Formula::number(round($sixths / 0.06, 10))),
      $this->setPenValue('saturation', Formula::number(0 === $max ? 0 : round(100 * $range / $max, 10))),
      $this->setPenValue('brightness', Formula::number(round($max / 2.55, 10))),
    ];
  }

  private static function clamped(Formula $value, int $min, int $max): Formula
  {
    return Formula::fn('MAX', Formula::number($min), Formula::fn('MIN', Formula::number($max), $value));
  }

  private function playSound(array $b, string $opcode): \DOMElement
  {
    $name = $this->menu($b, 'SOUND_MENU');
    if (null === $name && $this->model->soundCount($this->sprite_key) > 0) {
      return $this->call($this->soundBlock($opcode), ['sound' => $this->textInput($b, 'SOUND_MENU')]);
    }

    $sound = $this->model->sound($this->sprite_key, (string) $name);

    return null === $sound
      ? $this->note('play missing sound "'.$name.'"')
      : $this->brick('sound_play' === $opcode ? 'PlaySoundBrick' : 'PlaySoundAndWaitBrick', [], [], [$sound]);
  }

  /**
   * Pocket Code's sound bricks name one sound each. For a sound picked by a value, such as "play sound (pick random 1
   * to 5)", the sprite gets two custom blocks: "play sound" finds the sound's number like Scratch, "play sound number"
   * plays it. Being inputs, both values are worked out once: a random number asked again in every "if" would play no
   * sound or several.
   *
   * @return string proccode of "play sound"
   */
  private function soundBlock(string $opcode): string
  {
    if (isset($this->picking_blocks[$opcode])) {
      return $this->picking_blocks[$opcode];
    }

    $count = $this->model->soundCount($this->sprite_key);
    $until_done = 'sound_playuntildone' === $opcode ? ' until done' : '';
    $by_number = $this->addProcedure('play sound number %s'.$until_done, ['number'], [
      // A name that doesn't exist has the number NaN, for Catroid more than any other: no sound, like in Scratch.
      $this->brick('IfThenLogicBeginBrick', ['IF_CONDITION' => Formula::op('SMALLER_OR_EQUAL', Formula::input('number'), Formula::number($count))], [
        $this->list('ifBranchBricks', $this->choiceTree(Formula::input('number'), 1, $count, fn (int $sound): array => $this->soundBricks($sound, '' !== $until_done))),
      ]),
    ]);

    $sound = Formula::input('sound');
    $names = $this->model->helper($this->model->isStage($this->sprite_key) ? 'stage sound names' : 'sound names');
    // Scratch cuts the number off. MINUS makes NaN of text, where FLOOR and ROUND alone would make 0 of it.
    $number = self::wrappedIndex(Formula::fn('FLOOR', Formula::op('MINUS', $sound, Formula::number(1))), $count);

    return $this->picking_blocks[$opcode] = $this->addProcedure('play sound %s'.$until_done, ['sound'], [
      $this->call($by_number, ['number' => self::byNameOrNumber($sound, $names, $count, $number)]),
    ]);
  }

  /**
   * Plays the sound with this number.
   * "Until done" waits by itself: for PlaySoundAndWaitBrick, Catroid opens the file to read how long it takes, and it
   * would do so for all of the sounds at every call.
   *
   * @return list<\DOMElement>
   */
  private function soundBricks(int $number, bool $until_done): array
  {
    $play = $this->brick('PlaySoundBrick', [], [], [$this->model->soundElement($this->sprite_key, $number - 1)]);
    $seconds = Formula::number($this->model->soundSeconds($this->sprite_key, $number - 1));

    return $until_done ? [$play, $this->brick('WaitBrick', ['TIME_TO_WAIT_IN_SECONDS' => $seconds])] : [$play];
  }

  /**
   * Runs the bricks of the choice with this number, from $first to $last. Every "if" halves the choices: Pocket Code
   * passes nested ones in one step, but takes a step for each in a row.
   *
   * @param \Closure(int): list<\DOMElement> $bricks
   *
   * @return list<\DOMElement>
   */
  private function choiceTree(Formula $number, int $first, int $last, \Closure $bricks): array
  {
    if ($first === $last) {
      return $bricks($first);
    }

    $middle = intdiv($first + $last, 2);

    return [$this->brick('IfLogicBeginBrick', ['IF_CONDITION' => Formula::op('SMALLER_OR_EQUAL', $number, Formula::number($middle))], [
      $this->list('elseBranchBricks', $this->choiceTree($number, $middle + 1, $last, $bricks)),
      $this->list('ifBranchBricks', $this->choiceTree($number, $first, $middle, $bricks)),
    ])];
  }

  /**
   * Adds a custom block to the sprite.
   *
   * @param list<string>      $inputs their names
   * @param list<\DOMElement> $bricks
   *
   * @return string its proccode: the given one, unless the project has a block of that name
   */
  private function addProcedure(string $name, array $inputs, array $bricks): string
  {
    $proccode = $name;
    for ($n = 2; isset($this->procedures[$proccode]); ++$n) {
      $proccode = $name.' '.$n;
    }

    $id = self::uuid();
    $this->procedures[$proccode] = ['id' => $id, 'names' => $inputs, 'ids' => [], 'labels' => self::labels($proccode, $inputs), 'warp' => false];
    $this->added_scripts[] = $this->definition($id, $bricks);

    return $proccode;
  }

  private function procedureCall(array $b): \DOMElement
  {
    $proccode = (string) ($b['mutation']['proccode'] ?? '');
    $procedure = $this->procedures[$proccode] ?? null;
    if (null === $procedure) {
      return $this->note('call of the unknown custom block "'.$proccode.'"');
    }

    $inputs = [];
    foreach ($procedure['ids'] as $i => $argument_id) {
      if (isset($procedure['names'][$i])) {
        $name = $procedure['names'][$i];
        $input = isset($b['inputs'][$argument_id]) ? $this->formulaOfInput($b, $argument_id, 'text') : Formula::string('');
        $inputs[$name] = isset($this->text_inputs[$proccode][$name]) ? $this->asText($input, to_calculate: true) : $input;
      }
    }

    return $this->call($proccode, $inputs);
  }

  /** @param array<string, Formula> $inputs values by the name of the input */
  private function call(string $proccode, array $inputs): \DOMElement
  {
    $list = $this->doc->createElement('formulaList');
    foreach ($inputs as $name => $formula) {
      $list->appendChild($formula->toElement($this->doc, 'formula', ['input' => (string) $name]));
    }

    $brick = $this->brick('UserDefinedBrick');
    $brick->appendChild($list);
    $brick->appendChild($this->text('isCallingBrick', 'true'));
    $brick->appendChild($this->dataList($proccode));
    $brick->appendChild($this->text('userDefinedBrickID', $this->procedures[$proccode]['id']));

    return $brick;
  }

  private function dataList(string $proccode): \DOMElement
  {
    $list = $this->doc->createElement('userDefinedBrickDataList');
    $list->setAttribute(XStreamReferences::KEY, 'udb:'.$this->sprite_key.':'.$proccode);
    foreach ($this->procedures[$proccode]['labels'] as [$kind, $value]) {
      if ('label' === $kind) {
        $item = $this->doc->createElement('userDefinedBrickLabel');
        $item->appendChild($this->text('type', 'LABEL'));
        $item->appendChild($this->text('label', $value));
      } else {
        $item = $this->doc->createElement('userDefinedBrickInput');
        $item->appendChild($this->text('type', 'INPUT'));
        $item->appendChild($this->doc->createElement('input'))->appendChild($this->text('input', $value));
      }

      $list->appendChild($item);
    }

    return $list;
  }

  /** @return array<string, array{id: string, names: list<string>, ids: list<string>, labels: list<array{0: string, 1: string}>, warp: bool}> */
  private function collectProcedures(): array
  {
    $procedures = [];
    foreach ($this->blocks as $block) {
      if ('procedures_prototype' !== ($block['opcode'] ?? null)) {
        continue;
      }

      $mutation = $block['mutation'] ?? [];
      $proccode = (string) ($mutation['proccode'] ?? '');
      if ('' === $proccode || isset($procedures[$proccode])) {
        continue;
      }

      $ids = self::jsonList($mutation['argumentids'] ?? '[]');
      $names = [];
      foreach (self::jsonList($mutation['argumentnames'] ?? '[]') as $i => $name) {
        $unique = '' === trim($name) ? 'input' : $name;
        for ($n = 2; \in_array($unique, $names, true); ++$n) {
          $unique = $name.' '.$n;
        }

        $names[$i] = $unique;
      }

      $procedures[$proccode] = [
        'id' => self::uuid(),
        'names' => array_values($names),
        'ids' => $ids,
        'labels' => self::labels($proccode, $names),
        'warp' => true === ($mutation['warp'] ?? false) || 'true' === ($mutation['warp'] ?? null),
      ];
    }

    return $procedures;
  }

  /**
   * The inputs whose letters or length a custom block reads, itself or in a custom block it passes them on to. A
   * calculated number goes into them as text: inside, it can't be told from the text "42.0" any more.
   *
   * @return array<string, array<string, true>> proccode => names of the inputs
   */
  private function textInputs(): array
  {
    $input_in = function (array $block, string $name): ?string {
      $value = $this->blocks[$this->inputBlockId($block, $name) ?? ''] ?? [];

      return 'argument_reporter_string_number' === ($value['opcode'] ?? null) ? $this->field($value, 'VALUE') : null;
    };

    $read = []; // [proccode, name of the input], or null for a value that is no input
    $passed_on = []; // proccode => name of an input => what other custom blocks pass on to it, as in $read
    $positions = []; // proccode => id of an input => its position
    $seen = [];
    foreach ($this->blocks as $hat) {
      if ('procedures_definition' !== ($hat['opcode'] ?? null)) {
        continue;
      }

      $proccode = $this->blocks[$this->inputBlockId($hat, 'custom_block') ?? '']['mutation']['proccode'] ?? '';
      $ids = [$hat['next'] ?? null];
      while ([] !== $ids) {
        $id = array_pop($ids);
        if (!\is_string($id) || isset($seen[$id]) || !isset($this->blocks[$id])) {
          continue;
        }

        $seen[$id] = true;
        $block = $this->blocks[$id];
        $opcode = $block['opcode'] ?? null;
        array_push($ids, $block['next'] ?? null, ...array_column((array) ($block['inputs'] ?? []), 1));
        if ('operator_letter_of' === $opcode || 'operator_length' === $opcode) {
          $read[] = [$proccode, $input_in($block, 'STRING')];
        } elseif ('procedures_call' === $opcode) {
          // Goes through the inputs the call has, not those the block defines: that stays as small as the project.
          $called = $block['mutation']['proccode'] ?? '';
          $positions[$called] ??= array_flip($this->procedures[$called]['ids'] ?? []);
          foreach (array_keys((array) ($block['inputs'] ?? [])) as $argument_id) {
            $input = $input_in($block, (string) $argument_id);
            $passed_to = $this->procedures[$called]['names'][$positions[$called][$argument_id] ?? -1] ?? null;
            if (null !== $input && null !== $passed_to) {
              $passed_on[$called][$passed_to][] = [$proccode, $input];
            }
          }
        }
      }
    }

    $inputs = [];
    while ([] !== $read) {
      [$proccode, $name] = array_pop($read);
      if (null !== $name && !isset($inputs[$proccode][$name])) {
        $inputs[$proccode][$name] = true;
        array_push($read, ...$passed_on[$proccode][$name] ?? []);
      }
    }

    return $inputs;
  }

  /**
   * @param array<int, string> $names of the inputs
   *
   * @return list<array{0: string, 1: string}>
   */
  private static function labels(string $proccode, array $names): array
  {
    $labels = [];
    $argument = 0;
    foreach (preg_split('/(%[snb])/', $proccode, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
      if (1 === preg_match('/^%[snb]$/', $part)) {
        $labels[] = ['input', $names[$argument++] ?? 'input'];
      } elseif ('' !== trim($part)) {
        $labels[] = ['label', trim($part)];
      }
    }

    return $labels;
  }

  // ---- formulas ----

  private function number(array $b, string $name): Formula
  {
    return $this->formulaOfInput($b, $name, 'number');
  }

  private function textInput(array $b, string $name): Formula
  {
    return $this->formulaOfInput($b, $name, 'text');
  }

  private function condition(array $b, string $name): Formula
  {
    return $this->formulaOfInput($b, $name, 'bool');
  }

  /** Formula::asText(), where what it adds counts for MAX_NODES and MAX_TEXT_BYTES: it writes a variable's name again. */
  private function asText(Formula $value, bool $to_calculate = false): Formula
  {
    $text = $value->asText($to_calculate);
    $this->text_bytes += $text->text_bytes - $value->text_bytes;
    for ($i = $value->size; $i < $text->size; ++$i) {
      $this->spend();
    }

    return $text;
  }

  /** @param 'number'|'text'|'bool' $kind */
  private function formulaOfInput(array $b, string $name, string $kind): Formula
  {
    $input = $b['inputs'][$name] ?? null;
    $value = \is_array($input) ? ($input[1] ?? null) : null;
    // Paid once per use: a literal, or a block's fields (a reporter pays again in guarded(), which errs on the safe side).
    $literal = \is_array($value) ? ($value[1] ?? null) : null;
    $block_text = \is_string($value) && isset($this->blocks[$value]) ? self::textBytes($this->blocks[$value]) : 0;
    $this->spend(\is_scalar($literal) ? \strlen((string) $literal) : $block_text);
    $default = match ($kind) {
      'number' => Formula::number(0),
      'text' => Formula::string(''),
      'bool' => Formula::false(),
    };

    if (\is_array($value)) {
      return $this->primitive($value, $kind) ?? $default;
    }

    if (!\is_string($value) || !isset($this->blocks[$value])) {
      return $default;
    }

    $block = $this->blocks[$value];
    if ('text' === ($block['opcode'] ?? null) && 'text' === $kind) {
      return Formula::string($this->field($block, 'TEXT')); // "001" stays text
    }

    $fields = $block['fields'] ?? null;
    if (($block['shadow'] ?? false) && !str_starts_with((string) ($block['opcode'] ?? ''), 'math_') && 'text' !== ($block['opcode'] ?? null) && \is_array($fields) && [] !== $fields) {
      return Formula::literal(self::pair(reset($fields))[0]); // a menu, e.g. a costume name
    }

    return $this->guarded($value, fn (): Formula => $this->reporter($block));
  }

  /** @param 'number'|'text'|'bool' $kind */
  private function primitive(array $value, string $kind): ?Formula
  {
    return match ((int) ($value[0] ?? 0)) {
      4, 5, 6, 7, 8 => Formula::literal($value[1] ?? ''),
      10 => 'text' === $kind ? Formula::string((string) ($value[1] ?? '')) : Formula::literal($value[1] ?? ''),
      9, 11 => Formula::string((string) ($value[1] ?? '')),
      12 => Formula::variable((string) ($value[1] ?? '')),
      13 => Formula::userList((string) ($value[1] ?? '')),
      default => null,
    };
  }

  private function reporter(array $r): Formula
  {
    $opcode = (string) ($r['opcode'] ?? '');
    $n = fn (string $name): Formula => $this->number($r, $name);
    $t = fn (string $name): Formula => $this->textInput($r, $name);
    $c = fn (string $name): Formula => $this->condition($r, $name);

    switch ($opcode) {
      case 'math_number': case 'math_positive_number': case 'math_whole_number': case 'math_integer': case 'math_angle':
        return Formula::literal($this->field($r, 'NUM'));
      case 'text': return Formula::literal($this->field($r, 'TEXT'));
      case 'colour_picker': return Formula::string($this->field($r, 'COLOUR'));
        // operators
      case 'operator_add': return Formula::op('PLUS', $n('NUM1'), $n('NUM2'));
      case 'operator_subtract': return Formula::op('MINUS', $n('NUM1'), $n('NUM2'));
      case 'operator_multiply': return Formula::op('MULT', $n('NUM1'), $n('NUM2'));
      case 'operator_divide': return Formula::op('DIVIDE', $n('NUM1'), $n('NUM2'));
      case 'operator_lt': return Formula::op('SMALLER_THAN', $t('OPERAND1'), $t('OPERAND2'));
      case 'operator_equals': return Formula::op('EQUAL', $t('OPERAND1'), $t('OPERAND2'));
      case 'operator_gt': return Formula::op('GREATER_THAN', $t('OPERAND1'), $t('OPERAND2'));
      case 'operator_and': return Formula::op('LOGICAL_AND', $c('OPERAND1'), $c('OPERAND2'));
      case 'operator_or': return Formula::op('LOGICAL_OR', $c('OPERAND1'), $c('OPERAND2'));
      case 'operator_not': return Formula::unary('LOGICAL_NOT', $c('OPERAND'));
      case 'operator_random': return Formula::fn('RAND', $n('FROM'), $n('TO'));
      case 'operator_join': return Formula::fn('JOIN', $t('STRING1'), $t('STRING2'));
      case 'operator_letter_of': return Formula::fn('LETTER', $n('LETTER'), $this->asText($t('STRING')));
      case 'operator_length':
        $text = $t('STRING');

        return Formula::fn('LENGTH', $text->isVariable() ? $text : $this->asText($text)); // Catroid counts a variable's digits right
      case 'operator_contains':
        // Case-insensitive literal substring search, as in Scratch.
        return Formula::op('NOT_EQUAL', Formula::fn('REGEX', Formula::fn('JOIN3', Formula::string('(?iu)\Q'), $t('STRING2'), Formula::string('\E')), $t('STRING1')), Formula::string(''));
      case 'operator_mod': return Formula::fn('MOD', $n('NUM1'), $n('NUM2'));
      case 'operator_round': return Formula::fn('ROUND', $n('NUM'));
      case 'operator_mathop':
        $x = $n('NUM');

        return match (strtolower($this->field($r, 'OPERATOR'))) {
          'abs' => Formula::fn('ABS', $x), 'floor' => Formula::fn('FLOOR', $x), 'ceiling' => Formula::fn('CEIL', $x),
          'sqrt' => Formula::fn('SQRT', $x), 'sin' => Formula::fn('SIN', $x), 'cos' => Formula::fn('COS', $x),
          'tan' => Formula::fn('TAN', $x), 'asin' => Formula::fn('ARCSIN', $x), 'acos' => Formula::fn('ARCCOS', $x),
          'atan' => Formula::fn('ARCTAN', $x), 'ln' => Formula::fn('LN', $x), 'log' => Formula::fn('LOG', $x),
          'e ^' => Formula::fn('EXP', $x), '10 ^' => Formula::fn('POWER', Formula::number(10), $x),
          default => $this->unsupportedReporter($opcode),
        };

        // motion / looks / sound
      case 'motion_xposition': return Formula::sensor('OBJECT_X');
      case 'motion_yposition': return Formula::sensor('OBJECT_Y');
      case 'motion_direction': return Formula::sensor('MOTION_DIRECTION');
      case 'looks_size': return Formula::sensor('OBJECT_SIZE');
      case 'looks_costumenumbername':
        return Formula::sensor('name' === strtolower($this->field($r, 'NUMBER_NAME')) ? 'OBJECT_LOOK_NAME' : 'OBJECT_LOOK_NUMBER');
      case 'looks_backdropnumbername':
        $name = 'name' === strtolower($this->field($r, 'NUMBER_NAME'));
        if ($this->model->isStage($this->sprite_key)) {
          return Formula::sensor($name ? 'OBJECT_BACKGROUND_NAME' : 'OBJECT_BACKGROUND_NUMBER');
        }

        return $this->model->shadowVariable(null, $name ? 'backdrop name' : 'backdrop #') ?? $this->unsupportedReporter($opcode);
      case 'sound_volume': return Formula::number(100);
        // sensing
      case 'sensing_touchingobject': return $this->touching($this->menu($r, 'TOUCHINGOBJECTMENU'));
      case 'sensing_touchingcolor': return Formula::fn('COLLIDES_WITH_COLOR', $t('COLOR'));
      case 'sensing_coloristouchingcolor': return Formula::fn('COLOR_TOUCHES_COLOR', $t('COLOR'), $t('COLOR2'));
      case 'sensing_distanceto':
        $to = $this->menu($r, 'DISTANCETOMENU');
        if ('_mouse_' === $to) {
          return Formula::sensor('OBJECT_DISTANCE_TO');
        }

        [$x, $y] = $this->targetPosition($to);

        return Formula::fn('SQRT', Formula::op('PLUS',
          Formula::fn('POWER', Formula::op('MINUS', $x, Formula::sensor('OBJECT_X')), Formula::number(2)),
          Formula::fn('POWER', Formula::op('MINUS', $y, Formula::sensor('OBJECT_Y')), Formula::number(2))));
      case 'sensing_answer': return Formula::variable($this->model->helper('answer'));
      case 'sensing_keypressed':
        $key = mb_strtolower($this->menu($r, 'KEY_OPTION') ?? '');
        $held = array_map(fn (string $k): Formula => Formula::variable($this->model->helper('key '.$k)), 'any' === $key ? $this->model->keys() : array_intersect([$key], $this->model->keys()));

        return array_reduce(array_slice($held, 1), static fn (Formula $any, Formula $k): Formula => Formula::op('LOGICAL_OR', $any, $k), $held[0] ?? Formula::false());
      case 'sensing_mousedown': return Formula::sensor('FINGER_TOUCHED');
      case 'sensing_mousex': return Formula::sensor('FINGER_X');
      case 'sensing_mousey': return Formula::sensor('FINGER_Y');
      case 'sensing_loudness': return Formula::sensor('LOUDNESS');
      case 'sensing_timer': return Formula::sensor('TIMER');
      case 'sensing_current':
        return match (strtolower($this->field($r, 'CURRENTMENU'))) {
          'year' => Formula::sensor('DATE_YEAR'), 'month' => Formula::sensor('DATE_MONTH'), 'date' => Formula::sensor('DATE_DAY'),
          'hour' => Formula::sensor('TIME_HOUR'), 'minute' => Formula::sensor('TIME_MINUTE'), 'second' => Formula::sensor('TIME_SECOND'),
          'dayofweek' => Formula::op('PLUS', Formula::fn('MOD', Formula::sensor('DATE_WEEKDAY'), Formula::number(7)), Formula::number(1)),
          default => $this->unsupportedReporter($opcode),
        };
      case 'sensing_dayssince2000': return Formula::number(round((time() - 946684800) / 86400, 2));
      case 'sensing_username': return Formula::string('');
      case 'sensing_of': return $this->sensingOf($r);
        // data
      case 'data_variable': return Formula::variable($this->field($r, 'VARIABLE'));
      case 'data_listcontents': return Formula::userList($this->field($r, 'LIST'));
      case 'data_itemoflist': return Formula::fn('LIST_ITEM', $this->listIndex($r, 'INDEX') ?? Formula::number(1), Formula::userList($this->field($r, 'LIST')));
      case 'data_itemnumoflist': return Formula::fn('INDEX_OF_ITEM', $t('ITEM'), Formula::userList($this->field($r, 'LIST')));
      case 'data_lengthoflist': return Formula::fn('NUMBER_OF_ITEMS', Formula::userList($this->field($r, 'LIST')));
      case 'data_listcontainsitem': return Formula::fn('CONTAINS', Formula::userList($this->field($r, 'LIST')), $t('ITEM'));
        // custom block arguments
      case 'argument_reporter_string_number':
      case 'argument_reporter_boolean':
        $argument = $this->field($r, 'VALUE');

        return null !== $this->arguments && \in_array($argument, $this->arguments, true) ? Formula::input($argument) : Formula::string('');

      default:
        return $this->unsupportedReporter($opcode);
    }
  }

  /**
   * Scratch picks the costume or sound with that name, else treats the value as a number. The converter gives
   * such sprites a list of their costume or sound names to look the name up in.
   */
  private static function byNameOrNumber(Formula $value, string $names, int $count, ?Formula $number = null): Formula
  {
    $index = Formula::fn('INDEX_OF_ITEM', $value, Formula::userList($names));

    return Formula::fn('IF_THEN_ELSE', Formula::op('GREATER_THAN', $index, Formula::number(0)), $index, $number ?? self::wrapped($value, $count));
  }

  /**
   * Numbers wrap around like in Scratch: costume 4 of 3 is costume 1. Not with MOD: Catroid's MOD adds the divisor
   * in a loop until a negative dividend turns positive, which never ends for -1e20. ((r-1) - n*floor((r-1)/n)) + 1.
   */
  private static function wrapped(Formula $value, int $count): Formula
  {
    return self::wrappedIndex(Formula::op('MINUS', Formula::fn('ROUND', $value), Formula::number(1)), $count);
  }

  private static function wrappedIndex(Formula $zero_based, int $count): Formula
  {
    $n = Formula::number(max(1, $count));

    return Formula::op('PLUS', Formula::op('MINUS', $zero_based, Formula::op('MULT', $n, Formula::fn('FLOOR', Formula::op('DIVIDE', $zero_based, $n)))), Formula::number(1));
  }

  /**
   * A drum or instrument chosen by number. Catroid picks them from a fixed menu, so a computed number goes into a custom
   * block that picks with nested "if"s; Scratch wraps the number around. As the block's input, the number is worked out
   * once: a random one asked again in every "if" would pick nothing or several.
   *
   * @param list<string>                                          $names
   * @param string                                                $block  proccode of the custom block
   * @param array<string, Formula>                                $values what else the brick needs, by input name
   * @param \Closure(string, array<string, Formula>): \DOMElement $brick
   */
  private function pickByNumber(array $b, string $menu, array $names, string $block, array $values, \Closure $brick): \DOMElement
  {
    $chosen = $this->menu($b, $menu);
    if (null !== $chosen) {
      return $brick($names[(((int) $chosen - 1) % \count($names) + \count($names)) % \count($names)], $values);
    }

    $opcode = (string) $b['opcode'];
    if (!isset($this->picking_blocks[$opcode])) {
      $inputs = array_keys($values);
      $passed = array_combine($inputs, array_map(Formula::input(...), $inputs));
      $this->picking_blocks[$opcode] = $this->addProcedure($block, ['number', ...$inputs], $this->choiceTree(
        self::wrapped(Formula::input('number'), \count($names)),
        1,
        \count($names),
        fn (int $choice): array => [$brick($names[$choice - 1], $passed)],
      ));
    }

    return $this->call($this->picking_blocks[$opcode], ['number' => $this->number($b, $menu), ...$values]);
  }

  private function unsupportedReporter(string $opcode): Formula
  {
    $this->model->unsupported($opcode);

    return Formula::number(0);
  }

  private function sensingOf(array $r): Formula
  {
    $object = $this->menu($r, 'OBJECT');
    $property = $this->field($r, 'PROPERTY');
    if (null === $object) {
      return $this->unsupportedReporter('sensing_of');
    }

    if ('_stage_' === $object) {
      return match (strtolower($property)) {
        'backdrop #', 'backdrop name' => $this->model->isStage($this->sprite_key)
          ? Formula::sensor('backdrop name' === strtolower($property) ? 'OBJECT_BACKGROUND_NAME' : 'OBJECT_BACKGROUND_NUMBER')
          : ($this->model->shadowVariable(null, strtolower($property)) ?? $this->unsupportedReporter('sensing_of')),
        'volume' => Formula::number(100),
        default => Formula::variable($property), // a global variable
      };
    }

    return $this->model->shadowVariable($object, $property) ?? $this->unsupportedReporter('sensing_of');
  }

  /** The sprite's position as text; "finger on me" holds it from the last touch that hit the sprite. */
  public static function position(): Formula
  {
    return Formula::fn('JOIN3', Formula::sensor('OBJECT_X'), Formula::string(' '), Formula::sensor('OBJECT_Y'));
  }

  private function touching(?string $what): Formula
  {
    return match ($what) {
      null => Formula::false(),
      '_mouse_' => Formula::op('LOGICAL_OR', Formula::sensor('COLLIDES_WITH_FINGER'), Formula::op('EQUAL', Formula::variable($this->model->helper('finger on me')), self::position())),
      '_edge_' => Formula::sensor('COLLIDES_WITH_EDGE'),
      default => Formula::collision($this->model->spriteObjectName($what) ?? $what),
    };
  }

  /** @return array{0: Formula, 1: Formula} x and y of a motion target menu value */
  private function targetPosition(?string $target): array
  {
    return match ($target) {
      '_mouse_' => [Formula::sensor('FINGER_X'), Formula::sensor('FINGER_Y')],
      '_random_', null => [Formula::fn('RAND', Formula::number(-240), Formula::number(240)), Formula::fn('RAND', Formula::number(-180), Formula::number(180))],
      default => [$this->model->shadowVariable($target, 'x position') ?? Formula::number(0), $this->model->shadowVariable($target, 'y position') ?? Formula::number(0)],
    };
  }

  /** Scratch list indexes accept "last", "random" and "all"; null means "all". */
  private function listIndex(array $b, string $name, bool $insert = false): ?Formula
  {
    $literal = $this->literalOf($b, $name);
    $list = Formula::userList($this->field($b, 'LIST'));

    return match (null === $literal ? null : strtolower(trim($literal))) {
      'all' => null,
      'last' => $insert ? Formula::op('PLUS', Formula::fn('NUMBER_OF_ITEMS', $list), Formula::number(1)) : Formula::fn('NUMBER_OF_ITEMS', $list),
      'random', 'any' => Formula::fn('RAND', Formula::number(1), Formula::fn('NUMBER_OF_ITEMS', $list)),
      default => $this->number($b, $name),
    };
  }

  // ---- Scratch input helpers ----

  /** Value of a field such as VARIABLE: ["name", "id"]. */
  private function field(array $b, string $name): string
  {
    return self::pair($b['fields'][$name] ?? null)[0];
  }

  /**
   * A field's [name, id]. Some projects nest the pair one level deeper ([["name", "id"]]), which used to
   * become the name "Array" and lose the id.
   *
   * @return array{0: string, 1: ?string}
   */
  public static function pair(mixed $field): array
  {
    $field = is_array($field) ? $field : [];
    while (is_array($field[0] ?? null)) {
      $field = $field[0];
    }

    return [is_scalar($field[0] ?? null) ? (string) $field[0] : '', is_scalar($field[1] ?? null) ? (string) $field[1] : null];
  }

  private function inputBlockId(array $b, string $name): ?string
  {
    $value = $b['inputs'][$name][1] ?? null;

    return \is_string($value) ? $value : null;
  }

  /** The literal behind an input (a primitive or a shadow menu/text block), or null if it is computed. */
  private function literalOf(array $b, string $name): ?string
  {
    $input = $b['inputs'][$name] ?? null;
    if (!\is_array($input)) {
      return null;
    }

    $value = $input[1] ?? null;
    if (\is_array($value)) {
      return isset($value[1]) ? (string) $value[1] : null;
    }

    if (!\is_string($value) || !isset($this->blocks[$value]) || !($this->blocks[$value]['shadow'] ?? false)) {
      return null;
    }

    $fields = $this->blocks[$value]['fields'] ?? null;

    return !\is_array($fields) || [] === $fields ? null : self::pair(reset($fields))[0];
  }

  /** Selected value of a menu input (its shadow block holds the same-named field), or null if a reporter was dropped in. */
  private function menu(array $b, string $name): ?string
  {
    if (isset($b['fields'][$name])) {
      return $this->field($b, $name);
    }

    $block = $this->blocks[$this->inputBlockId($b, $name) ?? ''] ?? null;

    return null !== $block && ($block['shadow'] ?? false) ? $this->field($block, $name) : null;
  }

  private function broadcastName(array $b): ?string
  {
    $value = $b['inputs']['BROADCAST_INPUT'][1] ?? null;
    if (\is_array($value) && 11 === (int) ($value[0] ?? 0)) {
      return (string) $value[1];
    }

    $block = \is_string($value) ? ($this->blocks[$value] ?? null) : null;

    return null !== $block && 'event_broadcast_menu' === ($block['opcode'] ?? null) ? $this->field($block, 'BROADCAST_OPTION') : null;
  }

  private function monitor(array $b): \DOMElement
  {
    [$name, $id] = self::pair($b['fields']['VARIABLE'] ?? null);

    return $this->model->monitorElement($this->sprite_key, $name, $id);
  }

  private function variable(array $b): \DOMElement
  {
    [$name, $id] = self::pair($b['fields']['VARIABLE'] ?? null);

    return $this->model->variableElement($this->sprite_key, $name, $id);
  }

  private function userList(array $b): \DOMElement
  {
    [$name, $id] = self::pair($b['fields']['LIST'] ?? null);

    return $this->model->listElement($this->sprite_key, $name, $id);
  }

  // ---- XML helpers ----

  public function text(string $name, string $value): \DOMElement
  {
    $element = $this->doc->createElement($name);
    $element->appendChild($this->doc->createTextNode($value));

    return $element;
  }

  /** @param list<\DOMElement> $children */
  public function list(string $name, array $children): \DOMElement
  {
    $element = $this->doc->createElement($name);
    foreach ($children as $child) {
      $element->appendChild($child);
    }

    return $element;
  }

  /** @param array<string, mixed> $block */
  private static function textBytes(array $block): int
  {
    $bytes = \strlen(\is_scalar($block['opcode'] ?? null) ? (string) $block['opcode'] : '');
    foreach ((array) ($block['fields'] ?? []) as $field) {
      $bytes += \is_array($field) && \is_scalar($field[0] ?? null) ? \strlen((string) $field[0]) : 0;
    }

    $proccode = $block['mutation']['proccode'] ?? null;

    return $bytes + (\is_scalar($proccode) ? \strlen((string) $proccode) : 0);
  }

  /** @return list<string> */
  private static function jsonList(mixed $json): array
  {
    $data = \is_string($json) ? json_decode(ScratchFetcher::replaceUnpairedSurrogates($json), true) : $json;

    return \is_array($data) ? array_map(strval(...), array_values($data)) : [];
  }

  public static function uuid(): string
  {
    $bytes = random_bytes(16);
    $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
    $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
  }
}
