@web
Feature: On some page the top app bar should provide the user with additional functionalities.

  Scenario: The options button should be visible on the homepage
    Given I am on "/app"
    And I wait for the page to be loaded
    Then the element "#top-app-bar__default" should be visible
    And the element "#top-app-bar__btn-options" should be visible

  Scenario: The options button should be visible on project pages
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name      | owned by |
      | 1  | program 1 | Catrobat |
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    Then the element "#top-app-bar__default" should be visible
    And the element "#top-app-bar__btn-options" should be visible

  Scenario: The options should contain a share button on project pages
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name      | owned by |
      | 1  | program 1 | Catrobat |
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    Then the element "#top-app-bar__default" should be visible
    And the element "#top-app-bar__btn-options" should be visible
    Then the element "#top-app-bar__btn-share-page" should not be visible
    When I click "#top-app-bar__btn-options"
    Then the element "#top-app-bar__btn-share-page" should be visible
    And the element "#top-app-bar__btn-report-project + md-divider" should exist
    And the element "#top-app-bar__btn-share-page + md-divider" should exist

  Scenario: The options should contain a share button on user pages
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name      | owned by |
      | 1  | program 1 | Catrobat |
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    Then the element "#top-app-bar__default" should be visible
    And the element "#top-app-bar__btn-options" should be visible
    Then the element "#top-app-bar__btn-share-page" should not be visible
    When I click "#top-app-bar__btn-options"
    Then the element "#top-app-bar__btn-share-page" should be visible
    And the element "#top-app-bar__btn-report-user + md-divider" should exist
    And the element "#top-app-bar__btn-share-page + md-divider" should exist

  Scenario: The options menu does not start with a divider on a whitelisted user profile
    Given there are users:
      | id | name     | approved |
      | 1  | Catrobat | true     |
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    When I click "#top-app-bar__btn-options"
    Then the element "#top-app-bar__btn-report-user" should not exist
    And the element "#top-app-bar__options-menu > md-divider:first-child" should not exist
    And the element "#top-app-bar__btn-share-page" should be visible
    And the element "#top-app-bar__btn-share-page + md-divider" should exist
    And the element "#top-app-bar__btn-color-scheme" should be visible

  Scenario: The options menu does not start with a divider on a whitelisted project page
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name      | owned by | approved |
      | 1  | program 1 | Catrobat | true     |
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I click "#top-app-bar__btn-options"
    Then the element "#top-app-bar__btn-report-project" should not exist
    And the element "#top-app-bar__options-menu > md-divider:first-child" should not exist
    And the element "#top-app-bar__btn-share-page" should be visible
    And the element "#top-app-bar__btn-share-page + md-divider" should exist

  Scenario: The options menu does not start with a divider on an auto-hidden project for an admin
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are admins:
      | id | name  |
      | 2  | Admin |
    And there are projects:
      | id | name      | owned by | auto_hidden |
      | 1  | program 1 | Catrobat | true        |
    And I log in as "Admin"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I click "#top-app-bar__btn-options"
    Then the element "#top-app-bar__btn-report-project" should not exist
    And the element "#top-app-bar__options-menu > md-divider:first-child" should not exist
    And the element "#top-app-bar__btn-share-page" should be visible
    And the element "#top-app-bar__btn-share-page + md-divider" should exist

  Scenario: The options menu has no divider on a page without the share item
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And I log in as "Catrobat"
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    When I click "#top-app-bar__btn-options"
    Then the element "#top-app-bar__btn-share-page" should not exist
    And the element "#top-app-bar__options-menu > md-divider" should not exist
    And the element "#top-app-bar__btn-color-scheme" should be visible

  Scenario: The options menu keeps dividers between visible groups on a studio page
    Given there are studios:
      | id | name    | description | allow_comments | is_public |
      | 1  | studio1 | description | true           | true      |
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    When I click "#top-app-bar__btn-options"
    Then the element "#top-app-bar__btn-report-studio" should be visible
    And the element "#top-app-bar__studio-report-wrapper + md-divider" should exist
    And the element "#top-app-bar__btn-share-page" should be visible
    And the element "#top-app-bar__btn-share-page + md-divider" should exist
