@api @user
Feature: A user's project count counts only the projects their project list shows the viewer

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | Owner     | false    | not_required   |                |
      | 2  | Stranger  | false    | not_required   |                |
      | 3  | MinorUser | true     | granted        | parent@test.at |
    And there are projects:
      | id | name           | owned by | visible | auto_hidden | private | not_for_kids |
      | 1  | ShownProject   | Owner    | true    | false       | false   | 0            |
      | 2  | DeletedProject | Owner    | false   | false       | false   | 0            |
      | 3  | AutoHiddenProj | Owner    | true    | true        | false   | 0            |
      | 4  | PrivateProject | Owner    | true    | false       | true    | 0            |
      | 5  | AdultProject   | Owner    | true    | false       | false   | 1            |

  Scenario Outline: The profile counts what the viewer may see
    Given I use a valid JWT Bearer token for "<viewer>"
    When I GET "/api/users/1"
    Then the response status code should be "200"
    And the JSON response field "projects" should be "<count>"

    Examples:
      | viewer    | count |
      | Stranger  | 2     |
      | MinorUser | 1     |
      | Owner     | 3     |
