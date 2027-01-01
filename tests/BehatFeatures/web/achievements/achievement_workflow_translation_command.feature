@web @achievements
Feature: AchievementWorkflow_Translation_Command should retroactively unlock translation achievements

  Background:
    Given I run the update achievements command
    And there are users:
      | name     |
      | Catrobat |
    And there are projects:
      | id | name      | owned by |
      | 1  | project 1 | Catrobat |
      | 2  | project 2 | Catrobat |
      | 3  | project 3 | Catrobat |
      | 4  | project 4 | Catrobat |
      | 5  | project 5 | Catrobat |

  Scenario: Owner should get bilingual achievement when one project has custom translations for two languages
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 1          | fr       | name2 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should contain "Bilingual"
    And the "#unlocked-achievements" element should not contain "Trilingual"
    And the "#unlocked-achievements" element should not contain "Linguist"

  Scenario: Owner should get bilingual achievement when two projects each have a custom translations for a different language
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 2          | fr       | name2 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should contain "Bilingual"
    And the "#unlocked-achievements" element should not contain "Trilingual"
    And the "#unlocked-achievements" element should not contain "Linguist"

  Scenario: Owner should not get achievement when two projects have a custom translations for the same language
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 2          | en       | name2 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should not contain "Bilingual"
    And the "#unlocked-achievements" element should not contain "Trilingual"
    And the "#unlocked-achievements" element should not contain "Linguist"

  Scenario: Owner should get bilingual and trilingual achievements when one project has custom translations for three languages
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 1          | fr       | name2 |             |        |
      | 1          | it       | name3 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should contain "Bilingual"
    And the "#unlocked-achievements" element should contain "Trilingual"
    And the "#unlocked-achievements" element should not contain "Linguist"

  Scenario: Owner should get bilingual and trilingual achievements when three projects each have a custom translations for a different language
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 2          | fr       | name2 |             |        |
      | 3          | it       | name3 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should contain "Bilingual"
    And the "#unlocked-achievements" element should contain "Trilingual"
    And the "#unlocked-achievements" element should not contain "Linguist"

  Scenario: Owner should not get achievement when three projects have a custom translations for the same language
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 2          | en       | name2 |             |        |
      | 3          | en       | name3 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should not contain "Bilingual"
    And the "#unlocked-achievements" element should not contain "Trilingual"
    And the "#unlocked-achievements" element should not contain "Linguist"

  Scenario: Owner should get bilingual, trilingual and linguist achievements when one project has custom translations for five languages
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 1          | fr       | name2 |             |        |
      | 1          | it       | name3 |             |        |
      | 1          | de       | name4 |             |        |
      | 1          | ar       | name5 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should contain "Bilingual"
    And the "#unlocked-achievements" element should contain "Trilingual"
    And the "#unlocked-achievements" element should contain "Linguist"

  Scenario: Owner should get bilingual, trilingual and linguist achievements when five projects each have a custom translations for a different language
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 2          | fr       | name2 |             |        |
      | 3          | it       | name3 |             |        |
      | 4          | de       | name4 |             |        |
      | 5          | ar       | name5 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should contain "Bilingual"
    And the "#unlocked-achievements" element should contain "Trilingual"
    And the "#unlocked-achievements" element should contain "Linguist"

  Scenario: Owner should not get achievement when five projects have a custom translations for the same language
    Given there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 2          | en       | name2 |             |        |
      | 3          | en       | name3 |             |        |
      | 4          | en       | name4 |             |        |
      | 5          | en       | name5 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should not contain "Bilingual"
    And the "#unlocked-achievements" element should not contain "Trilingual"
    And the "#unlocked-achievements" element should not contain "Linguist"

  Scenario: Owner should get bilingual achievement for a project that is older than their newest 20
    Given there are projects:
      | id | name       | owned by | upload time      |
      | 6  | project 6  | Catrobat | 01.01.2014 12:00 |
      | 7  | project 7  | Catrobat | 01.01.2014 12:00 |
      | 8  | project 8  | Catrobat | 01.01.2014 12:00 |
      | 9  | project 9  | Catrobat | 01.01.2014 12:00 |
      | 10 | project 10 | Catrobat | 01.01.2014 12:00 |
      | 11 | project 11 | Catrobat | 01.01.2014 12:00 |
      | 12 | project 12 | Catrobat | 01.01.2014 12:00 |
      | 13 | project 13 | Catrobat | 01.01.2014 12:00 |
      | 14 | project 14 | Catrobat | 01.01.2014 12:00 |
      | 15 | project 15 | Catrobat | 01.01.2014 12:00 |
      | 16 | project 16 | Catrobat | 01.01.2014 12:00 |
      | 17 | project 17 | Catrobat | 01.01.2014 12:00 |
      | 18 | project 18 | Catrobat | 01.01.2014 12:00 |
      | 19 | project 19 | Catrobat | 01.01.2014 12:00 |
      | 20 | project 20 | Catrobat | 01.01.2014 12:00 |
      | 21 | project 21 | Catrobat | 01.01.2014 12:00 |
      | 22 | project 22 | Catrobat | 01.01.2014 12:00 |
      | 23 | project 23 | Catrobat | 01.01.2014 12:00 |
      | 24 | project 24 | Catrobat | 01.01.2014 12:00 |
      | 25 | project 25 | Catrobat | 01.01.2014 12:00 |
    And there are project custom translations:
      | project_id | language | name  | description | credit |
      | 1          | en       | name1 |             |        |
      | 1          | fr       | name2 |             |        |
    And I run the add translation user achievements command
    When I log in as "Catrobat"
    And I am on "/app/achievements"
    And I wait for the page to be loaded
    Then the "#unlocked-achievements" element should contain "Bilingual"
