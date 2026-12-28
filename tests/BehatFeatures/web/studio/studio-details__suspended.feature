@web @studio
Feature: A suspended user is told why a change to a studio is refused

  Background:
    Given there are users:
      | id | name        | profile_hidden |
      | 1  | StudioAdmin | false          |
      | 2  | Suspended   | true           |
    And there are studios:
      | id | name        | description | allow_comments | is_public |
      | 1  | OpenStudio  | join us     | true           | true      |
      | 2  | TheirStudio | a member    | true           | true      |
    And there are studio users:
      | id                                   | user        | studio_id | role   |
      | 00000000-0000-0000-0000-000000000001 | StudioAdmin | 1         | admin  |
      | 00000000-0000-0000-0000-000000000002 | StudioAdmin | 2         | admin  |
      | 00000000-0000-0000-0000-000000000003 | Suspended   | 2         | member |

  Scenario: Joining a studio
    Given I log in as "Suspended"
    And I am on "/app/studio/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click ".studio-detail__header__details__join-button"
    And I wait for AJAX to finish
    Then I wait for the element ".swal2-popup" to contain "Your account has been suspended"

  Scenario: Posting a comment
    Given I log in as "Suspended"
    And I am on "/app/studio/2"
    And I wait for the page to be loaded
    When I click "#comments-tab"
    And I wait for AJAX to finish
    And I fill in the element "[data-studio--comment-target='messageInput']" with "Hello studio!"
    And I click "[data-action='click->studio--comment#postComment']"
    And I wait for AJAX to finish
    Then I wait for the element ".swal2-popup" to contain "Your account has been suspended"
