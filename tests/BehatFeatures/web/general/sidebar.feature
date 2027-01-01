@homepage
Feature: Sidebar Navigation

  Scenario: Button opens and closes sidebar
    Given I am on the homepage
    And I wait for the page to be loaded
    Then the element "#sidebar" should not be visible
    And the element "#sidebar-overlay" should not be visible
    When I click "#top-app-bar__btn-sidebar-toggle"
    And I wait for the page to be loaded
    Then the url should match "/app/$"
    And the element "#sidebar" should be visible
    And the element "#sidebar-overlay" should be visible
    When I click "#top-app-bar__btn-sidebar-toggle"
    And I wait for the page to be loaded
    Then the url should match "/app/$"
    And the element "#sidebar" should not be visible
    And the element "#sidebar-overlay" should not be visible

  Scenario: Back button closes sidebar
    Given I am on the homepage
    And I wait for the page to be loaded
    And I open the menu
    And I click "#btn-login"
    And I wait for the page to be loaded
    And I click "#top-app-bar__btn-sidebar-toggle"
    And I wait for the page to be loaded
    Then the url should match "/app/login$"
    And the element "#sidebar" should be visible
    And the element "#sidebar-overlay" should be visible
    When I click browser's back button
    And I wait for the page to be loaded
    Then the url should match "/app/login"
    And I wait for the page to be loaded
    And the element "#sidebar" should not be visible
    And the element "#sidebar-overlay" should not be visible

  Scenario: Language menu is a keyboard-operable button that opens a modal dialog
    Given I am on the homepage
    And I wait for the page to be loaded
    And I open the menu
    Then the element "button#btn-language[type='button']" should exist
    And the element "dialog.language-body[aria-labelledby]" should exist
    And the element "dialog.language-body[open]" should not exist
    When I click "#btn-language"
    Then the element "dialog.language-body[open]" should be visible
    When I click "#language_button_cancel"
    Then the element "dialog.language-body[open]" should not exist

  Scenario: Escape closes the sidebar on a wide screen
    Given I use a 1280 x 800 viewport
    And I am on the homepage
    And I wait for the page to be loaded
    Then the element "#sidebar" should be visible
    When I press escape in the element "#top-app-bar__btn-sidebar-toggle"
    And I wait 500 milliseconds
    Then the element "#sidebar" should not be visible

  Scenario: Escape closes only the dialog that is open above the sidebar
    Given there are users:
      | name     |
      | Catrobat |
    And I use a 1280 x 800 viewport
    And I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    When I click "button[data-bs-target='#profile-settings-modal']"
    And I wait 1000 milliseconds
    Then the element "#profile-settings-modal" should be visible
    When I press escape in the element "#profile-settings-modal"
    And I wait 1000 milliseconds
    Then the element "#profile-settings-modal" should not be visible
    And the element "#sidebar" should be visible

  Scenario: Escape closes only the open reaction picker
    Given there are users:
      | name  |
      | Alice |
      | Bob   |
    And there are projects:
      | id | name      | owned by |
      | 1  | project 1 | Alice    |
    And I use a 1280 x 800 viewport
    And I log in as "Bob"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    When I click "#project-like-buttons"
    Then the element "#project-like-detail" should be visible
    When I press escape in the element "body"
    And I wait 500 milliseconds
    Then the element "#project-like-detail" should not be visible
    And the element "#sidebar" should be visible
