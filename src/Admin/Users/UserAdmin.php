<?php

declare(strict_types=1);

namespace App\Admin\Users;

use App\Admin\AutocompleteAccessTrait;
use App\DB\Entity\User\User;
use App\User\ReindexUserProjects;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Sonata\AdminBundle\Admin\AbstractAdmin;
use Sonata\AdminBundle\Datagrid\DatagridMapper;
use Sonata\AdminBundle\Datagrid\ListMapper;
use Sonata\AdminBundle\Form\FormMapper;
use Sonata\AdminBundle\Show\ShowMapper;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @phpstan-extends AbstractAdmin<User>
 */
class UserAdmin extends AbstractAdmin
{
  use AutocompleteAccessTrait;

  #[\Override]
  protected $classnameLabel = 'user';

  private bool $renamed = false;

  public function __construct(
    private readonly UserManager $userManager,
    private readonly EntityManagerInterface $entityManager,
    private readonly MessageBusInterface $bus,
  ) {
  }

  #[\Override]
  protected function generateBaseRoutePattern(bool $isChildAdmin = false): string
  {
    return 'user';
  }

  #[\Override]
  protected function prePersist(object $object): void
  {
    $this->userManager->updateUser($object, false);
  }

  #[\Override]
  protected function preUpdate(object $object): void
  {
    // Compared before the flush, which forgets the stored name.
    $stored = $this->entityManager->getUnitOfWork()->getOriginalEntityData($object);
    $this->renamed = ($stored['username'] ?? null) !== $object->getUsername();

    $this->userManager->updateUser($object, false);
  }

  #[\Override]
  protected function postUpdate(object $object): void
  {
    if ($this->renamed) {
      // The search index of each project carries the owner's username.
      $this->bus->dispatch(new ReindexUserProjects((string) $object->getId()));
    }
  }

  #[\Override]
  protected function configureFormOptions(array &$formOptions): void
  {
    $formOptions['validation_groups'] = ['Default'];

    if (!$this->hasSubject() || null === $this->getSubject()->getId()) {
      $formOptions['validation_groups'][] = 'Registration';
    } else {
      $formOptions['validation_groups'][] = 'Profile';
    }
  }

  #[\Override]
  protected function configureListFields(ListMapper $list): void
  {
    $list
      ->addIdentifier('username')
      ->add('email')
      ->add('enabled', null, ['editable' => true])
      ->add('verified', null, ['editable' => true])
      ->add('approved', null, ['editable' => true, 'label' => 'Whitelisted'])
      ->add('is_minor', null, ['label' => 'Minor'])
      ->add('consent_status', null, ['label' => 'Consent'])
      ->add('createdAt')
      ->add('lastLogin')
    ;

    $list->add(ListMapper::NAME_ACTIONS, ListMapper::TYPE_ACTIONS, [
      'translation_domain' => 'SonataAdminBundle',
      'actions' => [
        'edit' => [],
      ],
    ]);
  }

  #[\Override]
  protected function configureDatagridFilters(DatagridMapper $filter): void
  {
    $filter
      ->add('id')
      ->add('username')
      ->add('email')
      ->add('verified')
      ->add('approved', null, ['label' => 'Whitelisted'])
      ->add('is_minor', null, ['label' => 'Minor'])
      ->add('consent_status')
      ->add('createdAt')
      ->add('lastLogin')
    ;
  }

  #[\Override]
  protected function configureShowFields(ShowMapper $show): void
  {
    $show
      ->add('username')
      ->add('email')
      ->add('verified')
      ->add('approved', null, ['label' => 'Whitelisted'])
    ;
  }

  #[\Override]
  protected function configureFormFields(FormMapper $form): void
  {
    $form
      ->with('general', ['class' => 'col-md-4'])
      ->add('username')
      ->add('email')
      ->add('verified')
      ->add('approved', null, ['label' => 'Whitelisted'])
      ->add('plainPassword', PasswordType::class, [
        'required' => (!$this->hasSubject() || null === $this->getSubject()->getId()),
      ])
      ->add('enabled')
      ->end()
      ->with('roles', ['class' => 'col-md-8'])
      ->add('realRoles', RolesMatrixType::class, [
        'label' => false,
        'multiple' => true,
        'required' => false,
      ])
      ->end()
    ;
  }

  #[\Override]
  protected function configureExportFields(): array
  {
    // Allowlist: the default exports every mapped column, including tokens and
    // columns without a getter (profile_hidden_at), which made the export fail.
    return ['id', 'username', 'email', 'enabled', 'verified', 'approved', 'is_minor', 'consent_status', 'createdAt', 'lastLogin'];
  }
}
