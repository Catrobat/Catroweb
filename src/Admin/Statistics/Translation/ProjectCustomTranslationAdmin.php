<?php

declare(strict_types=1);

namespace App\Admin\Statistics\Translation;

use App\Admin\Projects\ProjectsAdmin;
use App\DB\Entity\Project\Project;
use App\DB\Entity\Translation\ProjectCustomTranslation;
use Sonata\AdminBundle\Admin\AbstractAdmin;
use Sonata\AdminBundle\Datagrid\ListMapper;
use Sonata\AdminBundle\Form\FormMapper;
use Sonata\AdminBundle\Form\Type\ModelAutocompleteType;
use Sonata\AdminBundle\Route\RouteCollectionInterface;

/**
 * @phpstan-extends AbstractAdmin<ProjectCustomTranslation>
 */
class ProjectCustomTranslationAdmin extends AbstractAdmin
{
  #[\Override]
  protected function generateBaseRouteName(bool $isChildAdmin = false): string
  {
    return 'admin_project_custom_translation';
  }

  #[\Override]
  protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
  {
    return 'statistics/translation/project/custom';
  }

  #[\Override]
  protected function configureExportFields(): array
  {
    return ['id', 'project.id', 'language', 'name', 'description', 'credits'];
  }

  /**
   * {@inheritdoc}
   *
   * Fields to be shown on lists
   */
  #[\Override]
  protected function configureListFields(ListMapper $list): void
  {
    $list
      ->add('id')
      ->add('project', null, ['admin_code' => 'admin.block.projects.overview'])
      ->add('language')
      ->add('name')
      ->add('description')
      ->add('credits')
      ->add(ListMapper::NAME_ACTIONS, null, [
        'actions' => [
          'edit' => [],
          'delete' => [],
        ],
      ])
    ;
  }

  /**
   * {@inheritdoc}
   *
   * Fields to be shown on create/edit forms
   */
  #[\Override]
  protected function configureFormFields(FormMapper $form): void
  {
    $form
      ->add('project', ModelAutocompleteType::class, [
        'property' => 'name',
        'to_string_callback' => static fn (Project $project): string => (string) $project, // with the id: names repeat
        'minimum_input_length' => 1,
        'target_admin_access_action' => ProjectsAdmin::AUTOCOMPLETE,
        'btn_add' => false,
        'strict' => true,
      ], [
        'admin_code' => 'admin.block.projects.overview',
      ])
      ->add('language')
      ->add('name')
      ->add('description')
      ->add('credits')
    ;
  }

  #[\Override]
  protected function configureRoutes(RouteCollectionInterface $collection): void
  {
    $collection->remove('acl');
  }
}
