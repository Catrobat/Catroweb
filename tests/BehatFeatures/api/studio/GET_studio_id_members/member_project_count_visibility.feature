@api @studio
Feature: A member's studio_project_count counts only the projects the studio's project list shows the viewer

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | Admin     | false    | not_required   |                |
      | 2  | Owner     | false    | not_required   |                |
      | 3  | Stranger  | false    | not_required   |                |
      | 4  | MinorUser | true     | granted        | parent@test.at |
    And there are projects:
      | id | name           | owned by | visible | auto_hidden | private | not_for_kids |
      | 1  | ShownProject   | Admin    | true    | false       | false   | 0            |
      | 2  | AdultProject   | Admin    | true    | false       | false   | 1            |
      | 3  | HiddenProject  | Owner    | false   | false       | false   | 0            |
      | 4  | AutoHiddenProj | Owner    | true    | true        | false   | 0            |
      | 5  | PrivateProject | Owner    | true    | false       | true    | 0            |
    And there are studios:
      | id | name    | description | is_public |
      | 1  | Studio1 | Test studio | true      |
    And there are studio users:
      | id | user  | studio_name | role   | created_on          |
      | 1  | Admin | Studio1     | admin  | 2026-01-01 12:00:00 |
      | 2  | Owner | Studio1     | member | 2026-02-01 12:00:00 |
    And there are studio projects:
      | user  | studio_name | project_name   |
      | Admin | Studio1     | ShownProject   |
      | Admin | Studio1     | AdultProject   |
      | Owner | Studio1     | HiddenProject  |
      | Owner | Studio1     | AutoHiddenProj |
      | Owner | Studio1     | PrivateProject |

  Scenario: Guests count only publicly visible projects
    When I GET "/api/studios/1/members"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"Admin"'
    And the JSON response field "data.0.studio_project_count" should be "2"
    And the JSON response field "data.1.username" should be '"Owner"'
    And the JSON response field "data.1.studio_project_count" should be "0"

  Scenario Outline: Logged-in users count the projects they can see
    Given I use a valid JWT Bearer token for "<viewer>"
    When I GET "/api/studios/1/members"
    Then the response status code should be "200"
    And the JSON response field "data.0.studio_project_count" should be "<admin_count>"
    And the JSON response field "data.1.studio_project_count" should be "<owner_count>"

    Examples:
      | viewer    | admin_count | owner_count |
      | Stranger  | 2           | 0           |
      | Admin     | 2           | 0           |
      | Owner     | 2           | 3           |
      | MinorUser | 1           | 0           |

  Scenario: The banned members list counts the same way
    Given I use a valid JWT Bearer token for "Admin"
    And I request "POST" "/api/studios/1/members/2/ban"
    And the response status code should be "204"
    When I GET "/api/studios/1/banned-members"
    Then the response status code should be "200"
    And the JSON response field "data.0.username" should be '"Owner"'
    And the JSON response field "data.0.studio_project_count" should be "0"
