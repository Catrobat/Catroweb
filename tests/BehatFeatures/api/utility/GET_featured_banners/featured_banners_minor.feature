@api
Feature: GET /api/featured-banners hides banners of not-for-kids projects from minors

  Background:
    Given there are users:
      | id | name      | is_minor | consent_status | parent_email   |
      | 1  | Owner     | false    | not_required   |                |
      | 2  | AdultUser | false    | not_required   |                |
      | 3  | MinorUser | true     | granted        | parent@test.at |
    And there are projects:
      | id | name      | owned by  | not_for_kids |
      | 1  | SafeProj  | Owner     | 0            |
      | 2  | AdultProj | Owner     | 1            |
      | 3  | OwnProj   | MinorUser | 1            |
    And there are featured banners:
      | title        | active | priority | type    | project_id | url                   |
      | Safe banner  | 1      | 4        | project | 1          |                       |
      | Adult banner | 1      | 3        | project | 2          |                       |
      | Own banner   | 1      | 2        | project | 3          |                       |
      | Link banner  | 1      | 1        | link    |            | https://example.test/ |

  Scenario: Adults see banners of not-for-kids projects
    Given I use a valid JWT Bearer token for "AdultUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/featured-banners"
    Then the response status code should be "200"
    And the client response should contain "Safe banner"
    And the client response should contain "Adult banner"

  Scenario: Minors only see banners of their own not-for-kids projects
    Given I use a valid JWT Bearer token for "MinorUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/featured-banners"
    Then the response status code should be "200"
    And the client response should contain "Safe banner"
    And the client response should contain "Own banner"
    And the client response should contain "Link banner"
    And the client response should not contain "Adult banner"
