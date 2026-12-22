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
