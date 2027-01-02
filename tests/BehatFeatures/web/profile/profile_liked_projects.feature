@web @profile_page
Feature: Liked projects on the own profile
  In order to find a project again that I liked
  As a signed-in user
  I want to see the projects I reacted to on my own profile

  Background:
    Given there are users:
      | id | name      |
      | 1  | Catrobat  |
      | 2  | Fan       |
      | 3  | Collector |
    And there are projects:
      | id | name             | owned by |
      | 1  | project 1        | Catrobat |
      | 2  | project 2        | Catrobat |
      | 3  | paged project 01 | Catrobat |
      | 4  | paged project 02 | Catrobat |
      | 5  | paged project 03 | Catrobat |
      | 6  | paged project 04 | Catrobat |
      | 7  | paged project 05 | Catrobat |
      | 8  | paged project 06 | Catrobat |
      | 9  | paged project 07 | Catrobat |
      | 10 | paged project 08 | Catrobat |
      | 11 | paged project 09 | Catrobat |
      | 12 | paged project 10 | Catrobat |
      | 13 | paged project 11 | Catrobat |
      | 14 | paged project 12 | Catrobat |
      | 15 | paged project 13 | Catrobat |
      | 16 | paged project 14 | Catrobat |
      | 17 | paged project 15 | Catrobat |
      | 18 | paged project 16 | Catrobat |
      | 19 | paged project 17 | Catrobat |
      | 20 | paged project 18 | Catrobat |
      | 21 | paged project 19 | Catrobat |
      | 22 | paged project 20 | Catrobat |
      | 23 | paged project 21 | Catrobat |
      | 24 | paged project 22 | Catrobat |
      | 25 | paged project 23 | Catrobat |
      | 26 | paged project 24 | Catrobat |
      | 27 | paged project 25 | Catrobat |
      | 28 | paged project 26 | Catrobat |
      | 29 | paged project 27 | Catrobat |
      | 30 | paged project 28 | Catrobat |
      | 31 | paged project 29 | Catrobat |
      | 32 | paged project 30 | Catrobat |
      | 33 | paged project 31 | Catrobat |
      | 34 | paged project 32 | Catrobat |
      | 35 | paged project 33 | Catrobat |
      | 36 | paged project 34 | Catrobat |
      | 37 | paged project 35 | Catrobat |
    And there are project reactions:
      | user      | project | type | created at       |
      | Fan       | 2       | love | 01.02.2026 12:00 |
      | Collector | 3       | love | 01.01.2026 12:03 |
      | Collector | 4       | love | 01.01.2026 12:04 |
      | Collector | 5       | love | 01.01.2026 12:05 |
      | Collector | 6       | love | 01.01.2026 12:06 |
      | Collector | 7       | love | 01.01.2026 12:07 |
      | Collector | 8       | love | 01.01.2026 12:08 |
      | Collector | 9       | love | 01.01.2026 12:09 |
      | Collector | 10      | love | 01.01.2026 12:10 |
      | Collector | 11      | love | 01.01.2026 12:11 |
      | Collector | 12      | love | 01.01.2026 12:12 |
      | Collector | 13      | love | 01.01.2026 12:13 |
      | Collector | 14      | love | 01.01.2026 12:14 |
      | Collector | 15      | love | 01.01.2026 12:15 |
      | Collector | 16      | love | 01.01.2026 12:16 |
      | Collector | 17      | love | 01.01.2026 12:17 |
      | Collector | 18      | love | 01.01.2026 12:18 |
      | Collector | 19      | love | 01.01.2026 12:19 |
      | Collector | 20      | love | 01.01.2026 12:20 |
      | Collector | 21      | love | 01.01.2026 12:21 |
      | Collector | 22      | love | 01.01.2026 12:22 |
      | Collector | 23      | love | 01.01.2026 12:23 |
      | Collector | 24      | love | 01.01.2026 12:24 |
      | Collector | 25      | love | 01.01.2026 12:25 |
      | Collector | 26      | love | 01.01.2026 12:26 |
      | Collector | 27      | love | 01.01.2026 12:27 |
      | Collector | 28      | love | 01.01.2026 12:28 |
      | Collector | 29      | love | 01.01.2026 12:29 |
      | Collector | 30      | love | 01.01.2026 12:30 |
      | Collector | 31      | love | 01.01.2026 12:31 |
      | Collector | 32      | love | 01.01.2026 12:32 |
      | Collector | 33      | love | 01.01.2026 12:33 |
      | Collector | 34      | love | 01.01.2026 12:34 |
      | Collector | 35      | love | 01.01.2026 12:35 |
      | Collector | 36      | love | 01.01.2026 12:36 |
      | Collector | 37      | love | 01.01.2026 12:37 |

  Scenario: The liked projects are in their own tab
    Given I log in as "Fan"
    And I am on "/app/user"
    And I wait for the page to be loaded
    Then the "#liked-projects-tab" element should contain "Liked projects"
    And the element "#liked-projects" should not be visible
    When I click "#liked-projects-tab"
    Then I wait for the element "#liked-projects" to contain "project 2"
    And the element "#liked-projects" should be visible
    And the element "#own-projects" should not be visible
    And I should see 1 "#liked-projects .project-list__project"

  Scenario: A user without liked projects sees an empty text
    Given I log in as "Catrobat"
    And I am on "/app/user"
    And I wait for the page to be loaded
    When I click "#liked-projects-tab"
    Then I wait for the element "#liked-projects" to contain "There are currently no projects."

  Scenario: More liked projects are loaded while scrolling
    Given I log in as "Collector"
    And I am on "/app/user"
    And I wait for the page to be loaded
    When I click "#liked-projects-tab"
    Then I wait for the element "#liked-projects" to contain "paged project 35"
    When I scroll to the bottom of the page
    Then I wait for the element "#liked-projects" to contain "paged project 01"
    And I scroll to the top of the page
    And I should see 35 "#liked-projects .project-list__project"

  Scenario: The profile of somebody else does not show their liked projects
    Given I log in as "Catrobat"
    And I am on "/app/user/2"
    And I wait for the page to be loaded
    Then the element "#tab-projects" should exist
    And the element "#liked-projects-tab" should not exist
    And the element "#liked-projects" should not exist

  Scenario: A guest does not see the liked projects of a user
    Given I am on "/app/user/2"
    And I wait for the page to be loaded
    Then the element "#tab-projects" should exist
    And the element "#liked-projects-tab" should not exist
    And the element "#liked-projects" should not exist
