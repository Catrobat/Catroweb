<?php

declare(strict_types=1);

namespace Tests\PhpUnit\Project\CodeView;

use App\DB\Entity\Project\Project;
use App\Project\CodeView\CodeExportRunner;
use App\Project\CodeView\CodeTreeBuilder;
use App\Project\CodeView\CodeTreeBuildException;
use App\Project\CodeView\CodeViewExportStore;
use App\Project\CodeView\CodeViewLocalizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @internal
 */
#[CoversClass(CodeTreeBuilder::class)]
class CodeTreeBuilderTest extends TestCase
{
  private const array EXPORT = [
    'files_in_scene_folders' => true,
    'scenes' => [[
      'name' => 'Scene 1',
      'objects' => [
        [
          'name' => 'Cat',
          'looks' => [['name' => 'cat', 'file' => 'cat 1.png']],
          'sounds' => [['name' => 'meow', 'file' => 'meow.mp3']],
          'scripts' => [[
            'type' => 'StartScript',
            'category' => 'event',
            'commented_out' => false,
            'parts' => [['kind' => 'label', 'text' => "\x01s:brick_when_started\x02"]],
            'bricks' => [[
              'type' => 'IfLogicBeginBrick',
              'category' => 'control',
              'commented_out' => true,
              'parts' => [['kind' => 'label', 'text' => 'If'], ['kind' => 'formula', 'text' => '1 < 2']],
              'sections' => [
                ['bricks' => [['type' => 'WaitBrick', 'category' => 'control', 'parts' => [['kind' => 'label', 'text' => "\x01s:brick_wait\x02"]]]]],
                ['parts' => [['kind' => 'label', 'text' => 'Else']], 'bricks' => []],
                ['parts' => [['kind' => 'label', 'text' => 'End if']], 'bricks' => []],
              ],
            ]],
          ]],
        ],
        ['name' => 'Group', 'looks' => [], 'sounds' => [], 'scripts' => [], 'group' => [
          ['name' => 'Member', 'looks' => [], 'sounds' => [], 'scripts' => []],
        ]],
      ],
    ]],
  ];

  public function testTheCodeViewInTheViewersLanguage(): void
  {
    $tree = $this->builder(self::EXPORT)->buildCodeTree($this->project(), 'de');

    $cat = $tree['scenes'][0]['objects'][0];
    $this->assertSame('Cat', $cat['name']);
    $this->assertFalse($cat['is_group']);
    $script = $cat['scripts'][0];
    $this->assertSame([['kind' => 'label', 'text' => 'When scene starts']], $script['parts']);
    $if = $script['bricks'][0];
    $this->assertSame('IfLogicBeginBrick', $if['type']);
    $this->assertTrue($if['commented_out']);
    $this->assertNull($if['bricks']);
    $this->assertSame('Warte', $if['sections'][0]['bricks'][0]['parts'][0]['text']);
    $this->assertSame('Else', $if['sections'][1]['parts'][0]['text']);
    $this->assertCount(3, $if['sections']);
  }

  public function testLooksSoundsAndGroups(): void
  {
    $tree = $this->builder(self::EXPORT)->buildCodeTree($this->project(), 'en');

    $cat = $tree['scenes'][0]['objects'][0];
    $this->assertSame('/project-files/p1/assets/Scene%201/images/cat%201.png', $cat['looks'][0]['url']);
    $this->assertSame('/project-files/p1/assets/Scene%201/sounds/meow.mp3', $cat['sounds'][0]['url']);
    $group = $tree['scenes'][0]['objects'][1];
    $this->assertTrue($group['is_group']);
    $this->assertSame('Member', $group['children'][0]['name']);
  }

  public function testLooksAndSoundsOfScenesWithSpecialCharactersPointToTheEncodedFolder(): void
  {
    $export = self::EXPORT;
    $export['scenes'][0]['name'] = 'Level 1: Start';

    $tree = $this->builder($export)->buildCodeTree($this->project(), 'en');

    $cat = $tree['scenes'][0]['objects'][0];
    $this->assertSame('Level 1: Start', $tree['scenes'][0]['name']);
    $this->assertSame('/project-files/p1/assets/Level%201%253A%20Start/images/cat%201.png', $cat['looks'][0]['url']);
    $this->assertSame('/project-files/p1/assets/Level%201%253A%20Start/sounds/meow.mp3', $cat['sounds'][0]['url']);
  }

  public function testProjectsWithoutSceneFoldersKeepFilesAtTheTop(): void
  {
    $tree = $this->builder(['files_in_scene_folders' => false] + self::EXPORT)->buildCodeTree($this->project(), 'en');

    $this->assertSame('/project-files/p1/assets/images/cat%201.png', $tree['scenes'][0]['objects'][0]['looks'][0]['url']);
  }

  public function testProjectAndLocalVariableAndListDeclarations(): void
  {
    $export = [
      'files_in_scene_folders' => false,
      'symbols' => [
        ['id' => 'name-0', 'kind' => 'variable', 'scope' => 'project', 'name' => 'score'],
        ['id' => 'name-1', 'kind' => 'variable', 'scope' => 'multiplayer', 'name' => 'turn'],
        ['id' => 'name-2', 'kind' => 'list', 'scope' => 'project', 'name' => 'items'],
        ['id' => 'name-3', 'kind' => 'variable', 'scope' => 'sprite-0', 'name' => 'hp'],
        ['id' => 'name-4', 'kind' => 'list', 'scope' => 'sprite-0', 'name' => 'bag'],
        ['id' => 'name-5', 'kind' => 'variable', 'scope' => 'sprite-2', 'name' => 'cooldown'],
        ['id' => 'name-6', 'kind' => 'variable', 'scope' => 'sprite-3', 'name' => 'stageFlag'],
      ],
      'scenes' => [
        [
          'name' => 'Scene 1',
          'objects' => [
            [
              'name' => 'Hero',
              'looks' => [],
              'sounds' => [],
              'scripts' => [[
                'type' => 'StartScript',
                'category' => 'event',
                'parts' => [['kind' => 'label', 'text' => 'When scene starts']],
                'bricks' => [[
                  'type' => 'SetVariableBrick',
                  'category' => 'data',
                  'parts' => [
                    ['kind' => 'choice', 'text' => 'score', 'segments' => [['kind' => 'variable', 'text' => 'score', 'source' => 'score', 'symbol' => 'name-0']]],
                    ['kind' => 'formula', 'text' => 'turn + hp', 'segments' => [
                      ['kind' => 'variable', 'text' => 'turn', 'source' => 'turn', 'symbol' => 'name-1'],
                      ['kind' => 'formula', 'text' => ' + '],
                      ['kind' => 'variable', 'text' => 'hp', 'source' => 'hp', 'symbol' => 'name-3'],
                    ]],
                  ],
                ]],
              ]],
            ],
            [
              'name' => 'Party',
              'looks' => [],
              'sounds' => [],
              'scripts' => [],
              'group' => [
                ['name' => 'Mage', 'looks' => [], 'sounds' => [], 'scripts' => []],
              ],
            ],
          ],
        ],
        [
          'name' => 'Scene 2',
          'objects' => [
            ['name' => 'Boss', 'looks' => [], 'sounds' => [], 'scripts' => []],
          ],
        ],
      ],
    ];

    $tree = $this->builder($export)->buildCodeTree($this->project(), 'en');
    $this->assertSame([
      [
        'scope' => 'project',
        'kind' => 'variable',
        'heading' => 'Variables for all actors and objects',
        'items' => [['name' => 'score', 'key' => 'name-0']],
      ],
      [
        'scope' => 'multiplayer',
        'kind' => 'variable',
        'heading' => 'Variables for connected devices',
        'items' => [['name' => 'turn', 'key' => 'name-1']],
      ],
      [
        'scope' => 'project',
        'kind' => 'list',
        'heading' => 'Lists for all actors and objects',
        'items' => [['name' => 'items', 'key' => 'name-2']],
      ],
    ], $tree['declarations']);

    $hero = $tree['scenes'][0]['objects'][0];
    $this->assertSame([
      [
        'scope' => 'local',
        'kind' => 'variable',
        'heading' => 'Variables for this actor or object only',
        'items' => [['name' => 'hp', 'key' => 'name-3']],
      ],
      [
        'scope' => 'local',
        'kind' => 'list',
        'heading' => 'Lists for this actor or object only',
        'items' => [['name' => 'bag', 'key' => 'name-4']],
      ],
    ], $hero['declarations']);

    $brick = $hero['scripts'][0]['bricks'][0];
    $this->assertSame('project', $brick['parts'][0]['segments'][0]['scope']);
    $this->assertSame('multiplayer', $brick['parts'][1]['segments'][0]['scope']);
    $this->assertSame('local', $brick['parts'][1]['segments'][2]['scope']);

    $party = $tree['scenes'][0]['objects'][1];
    $this->assertSame([], $party['declarations']);
    $this->assertSame('cooldown', $party['children'][0]['declarations'][0]['items'][0]['name']);
    $this->assertSame('stageFlag', $tree['scenes'][1]['objects'][0]['declarations'][0]['items'][0]['name']);

    $german = $this->builder($export)->buildCodeTree($this->project(), 'de');
    $this->assertSame('Variablen für alle Figuren und Objekte', $german['declarations'][0]['heading']);
    $this->assertSame('Variablen für verbundene Geräte', $german['declarations'][1]['heading']);
    $this->assertSame('Listen für alle Figuren und Objekte', $german['declarations'][2]['heading']);
    $this->assertSame('Variablen nur für diese Figur oder dieses Objekt', $german['scenes'][0]['objects'][0]['declarations'][0]['heading']);
    $this->assertSame('Listen nur für diese Figur oder dieses Objekt', $german['scenes'][0]['objects'][0]['declarations'][1]['heading']);
  }

  public function testAProjectWhoseCodeCannotBeShown(): void
  {
    $this->expectException(CodeTreeBuildException::class);
    $this->builder(['error' => 'code.xml is not valid XML'])->buildCodeTree($this->project());
  }

  public function testAProjectWithoutFiles(): void
  {
    $this->expectException(CodeTreeBuildException::class);
    $this->builder(null)->buildCodeTree($this->project());
  }

  /**
   * @param array<string, mixed>|null $export
   */
  private function builder(?array $export): CodeTreeBuilder
  {
    $store = $this->createStub(CodeViewExportStore::class);
    $store->method('snapshot')->willReturn(null === $export ? null : ['code' => 'hash', 'export' => 'v1', 'data' => $export]);
    $requests = new RequestStack();
    $requests->push(Request::create('/api/projects/p1/code'));

    return new CodeTreeBuilder($store, new CodeViewLocalizer(new CodeExportRunner('tests/TestData/CodeExport', new NullLogger())), $requests);
  }

  private function project(): Project
  {
    $project = new Project();
    $project->setId('p1');

    return $project;
  }
}
