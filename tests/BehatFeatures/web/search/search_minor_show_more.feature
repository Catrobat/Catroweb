@web @search
Feature: A minor still gets Show more when the page lost not-for-kids projects to the filter

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | Uploader  | false    | not_required   |                |
      | 2  | MinorUser | true     | granted        | parent@test.at |
    And there are projects:
      | id | name      | owned by  | not_for_kids |
      | 1  | Rocket 01 | Uploader  | 1            |
      | 2  | Rocket 02 | Uploader  | 1            |
      | 3  | Rocket 03 | Uploader  | 1            |
      | 4  | Rocket 04 | Uploader  | 1            |
      | 5  | Rocket 05 | Uploader  | 1            |
      | 6  | Rocket 06 | Uploader  | 1            |
      | 7  | Rocket 07 | Uploader  | 1            |
      | 8  | Rocket 08 | Uploader  | 1            |
      | 9  | Rocket 09 | Uploader  | 1            |
      | 10 | Rocket 10 | Uploader  | 1            |
      | 11 | Rocket 11 | Uploader  | 1            |
      | 12 | Rocket 12 | Uploader  | 1            |
      | 13 | Rocket 13 | Uploader  | 1            |
      | 14 | Rocket 14 | Uploader  | 1            |
      | 15 | Rocket 15 | Uploader  | 1            |
      | 16 | Rocket 16 | Uploader  | 0            |
      | 17 | Rocket 17 | Uploader  | 0            |
      | 18 | Rocket 18 | Uploader  | 0            |
      | 19 | Rocket 19 | Uploader  | 0            |
      | 20 | Rocket 20 | Uploader  | 0            |
      | 21 | Rocket 21 | Uploader  | 0            |
      | 22 | Rocket 22 | Uploader  | 0            |
      | 23 | Rocket 23 | Uploader  | 0            |
      | 24 | Rocket 24 | Uploader  | 0            |
      | 25 | Rocket 25 | Uploader  | 0            |
      | 26 | Rocket 26 | Uploader  | 0            |
      | 27 | Rocket 27 | Uploader  | 0            |
      | 28 | Rocket 28 | Uploader  | 0            |
      | 29 | Rocket 29 | Uploader  | 0            |
      | 30 | Rocket 30 | Uploader  | 0            |
      | 31 | Rocket 31 | Uploader  | 0            |
      | 32 | Rocket 32 | Uploader  | 0            |
    And I wait for the search index to be updated

  Scenario: The page is shorter than 30 for a minor, but more projects match
    Given I log in as "MinorUser"
    And I am on "/app/search/Rocket"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#search-projects .search-card" to be visible
    Then the element "#search-projects .search-section__title__show-more" should be visible
