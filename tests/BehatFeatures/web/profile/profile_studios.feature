@web @profile_page
Feature: Profile page shows user studios with role badges and actions

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | User2    |
    And there are studios:
      | id | name          | description | allow_comments | is_public |
      | 1  | PublicStudio   | pub desc    | true           | true      |
      | 2  | PrivateStudio  | priv desc   | true           | false     |
    And there are studio users:
      | id | user     | studio_id | role   |
      | 1  | Catrobat | 1         | admin  |
      | 2  | Catrobat | 2         | member |

  Scenario: Studios count tab updates from API data on own profile
    Given I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then the element "#studios-count" should exist

  Scenario: Studios tab shows studio names on own profile
    Given I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    Then I should see "PublicStudio"
    And I should see "PrivateStudio"

  Scenario: Studio card shows admin pill for admin role
    Given I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    Then the element ".studios-list-item-wrapper[data-studio-id='1'] .studios-list-item--pill-admin" should be visible

  Scenario: Private studio card shows lock badge
    Given I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    Then the element ".studios-list-item-wrapper[data-studio-id='2'] .studios-list-item--badge" should be visible

  Scenario: Studio card has Open and Share menu items
    Given I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    And I click ".studios-list-item-wrapper[data-studio-id='1'] .projects-list-item--menu-btn"
    And I wait 500 milliseconds
    Then I should see "Open"
    And I should see "Share"

  Scenario: Member can leave studio from profile page
    Given I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    And I click ".studios-list-item-wrapper[data-studio-id='2'] .projects-list-item--menu-btn"
    And I wait 500 milliseconds
    And I click "[data-action='leave'][data-studio-id='2']"
    And I wait 500 milliseconds
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then the element ".studios-list-item-wrapper[data-studio-id='2']" should not exist

  Scenario: User with no studios sees empty state
    Given I log in as "User2"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    Then the element "#no-studios" should be visible

  Scenario: Other users profile shows studios tab with public studios
    Given I log in as "User2"
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    Then I should see "PublicStudio"

  Scenario: Leaving a studio from another user's profile keeps it listed there
    Given there are studio users:
      | user  | studio_id | role   |
      | User2 | 1         | member |
    And I log in as "User2"
    And I am on "/app/user/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    And I wait for AJAX to finish
    And I click ".studios-list-item-wrapper[data-studio-id='1'] .projects-list-item--menu-btn"
    And I wait 500 milliseconds
    And I click "[data-action='leave'][data-studio-id='1']"
    And I wait 500 milliseconds
    And I click ".swal2-confirm"
    And I wait for AJAX to finish
    Then the element "[data-action='leave'][data-studio-id='1']" should not exist
    And the element ".studios-list-item-wrapper[data-studio-id='1']" should be visible
    And the "#studios-count" element should contain "1"
    And the ".studios-list-item-wrapper[data-studio-id='1'] .studios-list-item--icons-text" element should contain "1"

  Scenario: Load more studios than fit on the first page
    Given there are studios:
      | id  | name     |
      | 101 | Studio01 |
      | 102 | Studio02 |
      | 103 | Studio03 |
      | 104 | Studio04 |
      | 105 | Studio05 |
      | 106 | Studio06 |
      | 107 | Studio07 |
      | 108 | Studio08 |
      | 109 | Studio09 |
      | 110 | Studio10 |
      | 111 | Studio11 |
      | 112 | Studio12 |
      | 113 | Studio13 |
      | 114 | Studio14 |
      | 115 | Studio15 |
      | 116 | Studio16 |
      | 117 | Studio17 |
      | 118 | Studio18 |
      | 119 | Studio19 |
      | 120 | Studio20 |
      | 121 | Studio21 |
    And there are studio users:
      | user  | studio_id | role   | created_on       |
      | User2 | 101       | member | 2026-01-01 12:00 |
      | User2 | 102       | member | 2026-01-02 12:00 |
      | User2 | 103       | member | 2026-01-03 12:00 |
      | User2 | 104       | member | 2026-01-04 12:00 |
      | User2 | 105       | member | 2026-01-05 12:00 |
      | User2 | 106       | member | 2026-01-06 12:00 |
      | User2 | 107       | member | 2026-01-07 12:00 |
      | User2 | 108       | member | 2026-01-08 12:00 |
      | User2 | 109       | member | 2026-01-09 12:00 |
      | User2 | 110       | member | 2026-01-10 12:00 |
      | User2 | 111       | member | 2026-01-11 12:00 |
      | User2 | 112       | member | 2026-01-12 12:00 |
      | User2 | 113       | member | 2026-01-13 12:00 |
      | User2 | 114       | member | 2026-01-14 12:00 |
      | User2 | 115       | member | 2026-01-15 12:00 |
      | User2 | 116       | member | 2026-01-16 12:00 |
      | User2 | 117       | member | 2026-01-17 12:00 |
      | User2 | 118       | member | 2026-01-18 12:00 |
      | User2 | 119       | member | 2026-01-19 12:00 |
      | User2 | 120       | member | 2026-01-20 12:00 |
      | User2 | 121       | member | 2026-01-21 12:00 |
    And I log in as "User2"
    And I am on "/app/user"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    When I click "#studios-count"
    Then I wait for the element "#studios-count" to contain "21"
    And I wait for the element "#studio-cards" to contain "Studio21"
    And the element "#studio-cards" should not contain "Studio01"
    And the element "#studios-load-more" should be visible
    When I click "#studios-load-more"
    Then I wait for the element "#studio-cards" to contain "Studio01"
    And the "#studio-cards" element should contain "Studio02"
    And the element "#studios-load-more" should not be visible
