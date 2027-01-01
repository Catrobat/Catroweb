@api
Feature: GET /api/featured-banners skips banners linking to projects hidden by moderation

  Background:
    Given there are users:
      | id | name  |
      | 1  | Owner |
    And there are projects:
      | id | name        | owned by | auto_hidden |
      | 1  | VisibleProj | Owner    | false       |
      | 2  | HiddenProj  | Owner    | true        |
    And there are featured banners:
      | title          | active | priority | type    | project_id | url                  |
      | Visible banner | 1      | 3        | project | 1          |                      |
      | Hidden banner  | 1      | 2        | project | 2          |                      |
      | Link banner    | 1      | 1        | link    |            | https://example.test/ |

  Scenario: Banners of hidden projects are not returned, banners without a project are
    When I request "GET" "/api/featured-banners"
    Then the response status code should be "200"
    And the client response should contain "Visible banner"
    And the client response should contain "Link banner"
    And the client response should not contain "Hidden banner"
