<?php

declare(strict_types=1);

namespace App\Project\Scratch\Converter;

/**
 * A Catrobat formula tree (FormulaElement) and its XStream serialization.
 */
final class Formula
{
  /** How many formula nodes this is, with everything in it. */
  public readonly int $size;

  /** The length of all names, texts and numbers in it. */
  public readonly int $text_bytes;

  /** Binary operator priorities from Catroid's Operators.java; used to place BRACKET nodes. */
  private const array PRIORITY = [
    'LOGICAL_OR' => 1, 'LOGICAL_AND' => 2,
    'EQUAL' => 3, 'NOT_EQUAL' => 4, 'SMALLER_THAN' => 4, 'SMALLER_OR_EQUAL' => 4, 'GREATER_THAN' => 4, 'GREATER_OR_EQUAL' => 4,
    'PLUS' => 5, 'MINUS' => 5, 'MULT' => 6, 'DIVIDE' => 6, 'POW' => 7,
  ];

  /**
   * @param list<Formula> $extra additionalChildren (third and later function arguments)
   */
  private function __construct(
    private readonly string $type,
    private readonly ?string $value,
    private readonly ?Formula $left = null,
    private readonly ?Formula $right = null,
    private readonly array $extra = [],
  ) {
    $this->size = 1 + ($left->size ?? 0) + ($right->size ?? 0) + array_sum(array_map(static fn (self $formula): int => $formula->size, $extra));
    $this->text_bytes = \strlen($value ?? '') + ($left->text_bytes ?? 0) + ($right->text_bytes ?? 0) + array_sum(array_map(static fn (self $formula): int => $formula->text_bytes, $extra));
  }

  /** A literal from Scratch: numbers become NUMBER (negatives as unary MINUS), everything else STRING. */
  public static function literal(mixed $raw): self
  {
    $text = trim((string) $raw);
    if (is_numeric($text) && is_finite((float) $text)) {
      $negative = str_starts_with($text, '-');
      $digits = ltrim($text, '+-');
      if (str_starts_with($digits, '.')) {
        $digits = '0'.$digits;
      }

      $number = new self('NUMBER', $digits);

      return $negative ? self::unary('MINUS', $number) : $number;
    }

    return self::string((string) $raw);
  }

  public static function number(int|float $value): self
  {
    return self::literal((string) $value);
  }

  public static function string(string $value): self
  {
    return new self('STRING', $value);
  }

  public static function op(string $operator, self $left, self $right): self
  {
    return new self('OPERATOR', $operator, $left, $right);
  }

  public static function unary(string $operator, self $operand): self
  {
    return new self('OPERATOR', $operator, null, $operand);
  }

  public static function fn(string $function, ?self $a = null, ?self $b = null, self ...$more): self
  {
    return new self('FUNCTION', $function, $a, $b, array_values($more));
  }

  public static function sensor(string $sensor): self
  {
    return new self('SENSOR', $sensor);
  }

  public static function variable(string $name): self
  {
    return new self('USER_VARIABLE', $name);
  }

  public static function userList(string $name): self
  {
    return new self('USER_LIST', $name);
  }

  public static function collision(string $sprite_name): self
  {
    return new self('COLLISION_FORMULA', $sprite_name);
  }

  public static function input(string $argument_name): self
  {
    return new self('USER_DEFINED_BRICK_INPUT', $argument_name);
  }

  public static function false(): self
  {
    return self::fn('FALSE');
  }

  /** Scratch rounds a number of repetitions, where Catroid cuts it off: "repeat (9 / 2)" runs 5 times, not 4. */
  public function rounded(): self
  {
    return 'NUMBER' === $this->type && ctype_digit((string) $this->value) ? $this : self::fn('ROUND', $this);
  }

  public function toElement(\DOMDocument $doc, string $name, array $attributes = []): \DOMElement
  {
    $element = $doc->createElement($name);
    foreach ($attributes as $attribute => $value) {
      $element->setAttribute($attribute, $value);
    }

    $extra = $doc->createElement('additionalChildren');
    foreach ($this->extra as $child) {
      $extra->appendChild($child->toElement($doc, 'org.catrobat.catroid.formulaeditor.FormulaElement'));
    }

    $element->appendChild($extra);
    if (null !== $this->left) {
      $element->appendChild($this->bracketed($this->left)->toElement($doc, 'leftChild'));
    }

    if (null !== $this->right) {
      $element->appendChild($this->bracketed($this->right)->toElement($doc, 'rightChild'));
    }

    $element->appendChild($doc->createElement('type', $this->type));
    if (null !== $this->value) {
      $element->appendChild($doc->createElement('value'))->appendChild($doc->createTextNode($this->value));
    }

    return $element;
  }

  public function isVariable(): bool
  {
    return 'USER_VARIABLE' === $this->type;
  }

  /**
   * The value as Scratch writes it, for reading its letters. Every number Catroid calculates is a double, and LETTER and
   * LENGTH take it with its decimal point: 42 has the four letters "42.0". JOIN leaves the ".0" out, but it also makes
   * "2.5" of the text "2.50", so text stays as it is. A variable can hold either; Catroid's LENGTH knows which.
   * A custom block's input is text already, see BlockConverter::textInputs().
   * ponytail: a list item can hold either, too, and loses that last zero. Numbers from 10 million on stay Java's.
   */
  public function asText(bool $to_calculate = false): self
  {
    return match (true) {
      $this->isVariable() => $this->variableAsText($to_calculate),
      \in_array($this->type, ['STRING', 'NUMBER', 'USER_DEFINED_BRICK_INPUT'], true),
      'SENSOR' === $this->type && \in_array($this->value, ['OBJECT_LOOK_NAME', 'OBJECT_BACKGROUND_NAME'], true),
      'FUNCTION' === $this->type && \in_array($this->value, ['JOIN', 'LETTER'], true) => $this,
      default => self::fn('JOIN', $this, self::string('')),
    };
  }

  /**
   * The text in a variable, up to its LENGTH: that doesn't count the ".0" of a number. But it is 8 for 12345678, which Java
   * writes as "1.2345678E7". Cut there, it is another number, so for calculations the ".0" is only left out if JOIN leaves it
   * out, too. JOIN gets the first 30 letters, more than a number has, as a text can be long.
   * This compares lengths and not the values: the browser player needs a millisecond to see that a text is no number.
   */
  private function variableAsText(bool $to_calculate): self
  {
    $start = fn (self $end): self => self::fn('SUBTEXT', self::number(1), $end, $this);
    // In brackets, LENGTH counts all letters, but says 0 for NaN. SUBTEXT is empty if the text is shorter than its end.
    $all = self::fn('MAX', self::number(3), self::fn('LENGTH', new self('BRACKET', null, null, $this)));
    $length = self::fn('LENGTH', $this);
    if ($to_calculate) {
      $joined = self::fn('JOIN', $start(self::fn('MIN', $all, self::number(30))), self::string(''));
      $length = self::fn('MAX', $length, self::fn('LENGTH', $joined));
    }

    return $start(self::fn('MIN', $all, $length));
  }

  /**
   * Pocket Code regenerates infix text from the tree without adding parentheses, so a child operator that binds
   * as loosely as its parent needs an explicit BRACKET, or the first edit in the app changes the meaning.
   */
  private function bracketed(self $child): self
  {
    if ('OPERATOR' !== $this->type || 'OPERATOR' !== $child->type) {
      return $child;
    }

    // A unary child: the parser needs brackets after a unary operator, e.g. not(not(x)). Under a binary operator,
    // unary minus takes only its one operand, but NOT (priority 4) also swallows a following "+ 1" or "* 2".
    if (null === $child->left) {
      return null === $this->left || 'LOGICAL_NOT' === $child->value ? new self('BRACKET', null, null, $child) : $child;
    }

    $parent_priority = null === $this->left ? 8 : (self::PRIORITY[$this->value] ?? 0); // unary binds tightest
    $child_priority = self::PRIORITY[$child->value] ?? 0;

    return $child_priority <= $parent_priority ? new self('BRACKET', null, null, $child) : $child;
  }
}
