@web @studio
Feature: A studio has a comment section

  Background:
    And there are users:
      | id | name        |
      | 1  | StudioAdmin |
      | 2  | StudioUser  |
      | 3  | Guest       |

    And there are studios:
      | id | name             | description     | allow_comments | is_public |
      | 1  | CatrobatStudio01 | hasADescription | true           | true      |
      | 2  | NoComments       | noComments      | false          | true      |

    And there are studio users:
      | id                                   | user        | studio_id | role   |
      | 00000000-0000-0000-0000-000000000001 | StudioAdmin | 1         | admin  |
      | 00000000-0000-0000-0000-000000000002 | StudioUser  | 1         | member |
      | 00000000-0000-0000-0000-000000000003 | StudioAdmin | 2         | admin  |

  Scenario: A guest gets a login link instead of the comments and comes back to the studio
    Given there are studio comments:
      | comment       | user        | studio_id |
      | Older comment | StudioAdmin | 1         |
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    When I click "#comments-tab"
    Then the element "#comments-pane" should be visible
    And the element "#comments-pane" should contain "Log in to read and write comments"
    And the element "[data-studio--comment-target='form']" should not exist
    And I should not see "Older comment"
    When I click "#comments-pane .comments-login-hint"
    And I wait for the page to be loaded
    Then I should be on "/app/login"
    When I fill in "_username" with "StudioUser"
    And I fill in "_password" with "123456"
    And I press "Login"
    And I wait for the page to be loaded
    Then the url should match "/app/studio/1"
    When I click "#comments-tab"
    Then I wait for the element "[data-studio--comment-target='container']" to contain "Older comment"
    And the element ".comments-login-hint" should not exist

  Scenario: Member posts a comment
    Given I log in as "StudioUser"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for the element "#comments-count" to contain "0"
    When I click "#comments-tab"
    And I wait for AJAX to finish
    And I fill in the element "[data-studio--comment-target='messageInput']" with "Hello studio!"
    And I click "[data-action='click->studio--comment#postComment']"
    And I wait for AJAX to finish
    Then I wait for the element "[data-studio--comment-target='container']" to contain "Hello studio!"
    And I wait for the element "#comments-count" to contain "1"

  Scenario: A new comment appears above the older ones
    Given there are studio comments:
      | comment       | user        | studio_id |
      | Older comment | StudioAdmin | 1         |
    And I log in as "StudioUser"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    When I click "#comments-tab"
    And I wait for the element "[data-studio--comment-target='container']" to contain "Older comment"
    And I fill in the element "[data-studio--comment-target='messageInput']" with "Newer comment"
    And I click "[data-action='click->studio--comment#postComment']"
    And I wait for the element "[data-studio--comment-target='container']" to contain "Newer comment"
    Then the element "[data-studio--comment-target='container'] .single-comment:first-child" should contain "Newer comment"

  Scenario: Admin deletes a comment
    Given I log in as "StudioAdmin"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for the element "#comments-count" to contain "0"
    When I click "#comments-tab"
    And I wait for AJAX to finish
    And I fill in the element "[data-studio--comment-target='messageInput']" with "Delete me"
    And I click "[data-action='click->studio--comment#postComment']"
    And I wait for AJAX to finish
    And I wait for the element "[data-studio--comment-target='container']" to contain "Delete me"
    And I wait for the element "#comments-count" to contain "1"
    When I click ".comment-delete-button"
    And I wait 500 milliseconds
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then the element "[data-studio--comment-target='container']" should not contain "Delete me"
    And I wait for the element "#comments-count" to contain "0"
    And the element "[data-studio--comment-target='noComments']" should not be visible

  Scenario: Comments disabled shows message
    Given I am on "/app/studio/2"
    And I wait for the page to be loaded
    When I click "#comments-tab"
    Then the element "#comments-pane" should contain "Comments have been disabled for this studio"
    And the element ".comments-login-hint" should not exist

  Scenario: Empty comment is rejected
    Given I log in as "StudioUser"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    When I click "#comments-tab"
    And I wait for AJAX to finish
    And I fill in the element "[data-studio--comment-target='messageInput']" with "   "
    And I click "[data-action='click->studio--comment#postComment']"
    And I wait 500 milliseconds
    Then the element "[data-studio--comment-target='noComments']" should be visible

  Scenario: Minors see no comments tab
    Given there are users:
      | id | name  | is_minor | consent_status | parent_email   |
      | 4  | Minor | true     | granted        | parent@test.at |
    And I log in as "Minor"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    Then the element "#projects-tab" should be visible
    And the element "#comments-tab" should not exist
    And the element "#comments-pane" should not exist
    And the element ".comments-login-hint" should not exist
