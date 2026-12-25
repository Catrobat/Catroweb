<?php

declare(strict_types=1);

namespace App\Admin;

/**
 * For an admin that other admins' ModelAutocompleteType fields search (users, projects, studios).
 *
 * Sonata checks the searched admin's "list" access by default, which scoped roles lack: a featured-banner editor may
 * not open the project list. Fields that pass 'target_admin_access_action' => self::AUTOCOMPLETE need only
 * ROLE_<ADMIN_CODE>_AUTOCOMPLETE (or _ALL), which returns names and ids, nothing else.
 */
trait AutocompleteAccessTrait
{
  public const string AUTOCOMPLETE = 'autocomplete';

  #[\Override]
  protected function getAccessMapping(): array
  {
    return [self::AUTOCOMPLETE => 'AUTOCOMPLETE'];
  }

  /**
   * Without list access, the search runs on the default parameters only: filter[...] and sorting from the URL would
   * tell a scoped role more than names (filter[email][value]=... on the user search shows whose email it is).
   */
  #[\Override]
  protected function configureFilterParameters(array $parameters): array
  {
    return $this->hasAccess('list') ? $parameters : $this->getDefaultFilterParameters();
  }
}
