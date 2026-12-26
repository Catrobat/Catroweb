@web @project_browse
Feature: Projects browse page shows user's projects and explore sections

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | User2    |
    And there are projects:
      | id | name      | owned by |
      | 1  | project 1 | Catrobat |
      | 2  | project 2 | User2    |

  Scenario: Logged-in user sees My Projects and Explore Projects sections
    Given I log in as "Catrobat"
    And I am on "/app/projects"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".projects-section" should be visible
    And I should see "project 1"

  Scenario: Not-logged-in user sees only Explore Projects
    Given I am on "/app/projects"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element ".projects-section" should be visible
    And I should see "project 2"

  Scenario: Upload FAB button is visible
    Given I am on "/app/projects"
    And I wait for the page to be loaded
    Then the element ".floating-action-button" should be visible

  Scenario: Upload FAB redirects logged-in user to upload page
    Given I log in as "Catrobat"
    And I am on "/app/projects"
    And I wait for the page to be loaded
    When I click ".floating-action-button"
    And I wait for the page to be loaded
    Then I should be on "/app/project/upload"

  Scenario: Upload FAB redirects not-logged-in user to login
    Given I am on "/app/projects"
    And I wait for the page to be loaded
    When I click ".floating-action-button"
    And I wait for the page to be loaded
    Then I should be on "/app/login"

  Scenario: A not-for-kids mark set by a moderator stays, and the owner is told why
    Given the not-for-kids status of project "1" is set to "2"
    And I log in as "Catrobat"
    And I am on "/app/projects"
    And I wait for the page to be loaded
    And I wait for the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--menu-btn" to be visible
    Then the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--nfk-badge" should be visible
    When I click "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--menu-btn"
    And I click "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] [data-action='toggle-nfk']"
    And I wait for AJAX to finish
    Then I should see "This setting has been locked by a moderator."
    And the element ".swal2-shown" should not exist
    And the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--nfk-badge" should be visible

  Scenario: Setting a not-for-kids project private and public again changes only the lock badge
    Given the not-for-kids status of project "1" is set to "1"
    And I log in as "Catrobat"
    And I am on "/app/projects"
    And I wait for the page to be loaded
    And I wait for the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--menu-btn" to be visible
    Then the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--lock-badge:not(.projects-list-item--nfk-badge)" should not exist
    When I click "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--menu-btn"
    And I click "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] [data-action='toggle-visibility']"
    And I wait for the element ".swal2-shown" to be visible
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--lock-badge:not(.projects-list-item--nfk-badge)" should be visible
    When I click "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--menu-btn"
    And I click "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] [data-action='toggle-visibility']"
    And I wait for the element ".swal2-shown" to be visible
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--lock-badge:not(.projects-list-item--nfk-badge)" should not exist
    And the element "[data-project--browse-target='myProjects'] .projects-list-item-wrapper[data-project-id='1'] .projects-list-item--nfk-badge" should be visible
