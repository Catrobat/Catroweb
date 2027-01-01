@admin
Feature: Admin pages search users, projects and studios instead of listing them all
  A select box of every user or project loads the whole table on each visit, even when its filter is closed.
  Filters and forms take a name instead and search while typing.

  Background:
    Given there are users:
      | id | name      |
      | 2  | Reporter  |
      | 3  | Owner     |
      | 4  | Bystander |
    And there are projects:
      | id | name              | owned by  |
      | 1  | owned project     | Owner     |
      | 2  | bystander project | Bystander |
    And there are studios:
      | id | name             |
      | 1  | bystander studio |
    And I am a logged in as super admin

  Scenario Outline: A form lists no users, projects or studios
    When I GET "<page>"
    Then the response status code should be "200"
    And the client response should not contain "<unlisted>"

    Examples:
      | page                                                | unlisted          |
      | /admin/project/1/edit                               | Bystander         |
      | /admin/project/approval/1/edit                      | Bystander         |
      | /admin/featured/banner/create                       | bystander project |
      | /admin/featured/banner/create                       | bystander studio  |
      | /admin/statistics/translation/project/custom/create | bystander project |

  Scenario: The project form still shows the owner
    When I GET "/admin/project/1/edit"
    Then the client response should contain "Owner"

  Scenario: The report queue filters by the reporter's name and lists no users
    Given there are moderation reports:
      | id                                   | reporter | content_type | content_id | category | state | created_at          |
      | 00000000-0000-0000-0000-000000000801 | Reporter | project      | 1          | spam     | new   | 2024-01-01 10:00:00 |
      | 00000000-0000-0000-0000-000000000802 | Owner    | project      | 1          | spam     | new   | 2024-01-01 11:00:00 |
    When I GET "/admin/moderation/report/list?filter[reporter__username][value]=Report"
    Then the response status code should be "200"
    And the client response should contain "00000000-0000-0000-0000-000000000801/acceptReport"
    And the client response should not contain "00000000-0000-0000-0000-000000000802/acceptReport"
    And the client response should not contain "Bystander"

  Scenario: The appeal queue filters by the appellant's name and lists no users
    Given there are moderation appeals:
      | id                                   | appellant | content_type | content_id | reason | state   | created_at          |
      | 00000000-0000-0000-0000-000000000901 | Owner     | project      | 1          | review | pending | 2024-01-01 10:00:00 |
      | 00000000-0000-0000-0000-000000000902 | Reporter  | project      | 1          | review | pending | 2024-01-01 11:00:00 |
    When I GET "/admin/moderation/appeal/list?filter[appellant__username][value]=Own"
    Then the response status code should be "200"
    And the client response should contain "00000000-0000-0000-0000-000000000901/approveAppeal"
    And the client response should not contain "00000000-0000-0000-0000-000000000902/approveAppeal"
    And the client response should not contain "Bystander"

  Scenario Outline: A form field finds a user, project or studio by name
    When I GET "/admin/core/get-autocomplete-items?_sonata_admin=<admin>&field=<field>&q=<query>"
    Then the response status code should be "200"
    And the client response should contain "<found>"
    And the client response should not contain "<not_found>"

    Examples:
      | admin                                             | field   | query     | found             | not_found        |
      | admin.block.projects.overview                     | user    | Bystander | Bystander         | Owner            |
      | admin.block.projects.approve                      | user    | Own       | Owner             | Bystander        |
      | admin.block.featured.banners                      | project | bystander | bystander project | owned project    |
      | admin.block.featured.banners                      | studio  | bystander | bystander studio  | owned project    |
      | admin.block.statistics.project_custom_translation | project | owned     | owned project     | bystander        |
