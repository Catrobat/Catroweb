@api @projects @remix-graph
Feature: Get project remix graph

  Background:
    Given there are users:
      | id | name     | password |
      | 1  | Catrobat | 123456   |
      | 2  | User1    | 123456   |
    And there are projects:
      | id | name      | owned by | visible |
      | 1  | project 1 | Catrobat | true    |
      | 2  | project 2 | User1    | true    |
      | 3  | project 3 | Catrobat | true    |
    And there are forward remix relations:
      | ancestor_id | descendant_id | depth |
      | 1           | 1             | 0     |
      | 1           | 2             | 1     |
      | 2           | 2             | 0     |
      | 3           | 3             | 0     |
    And there are backward remix relations:
      | parent_id | child_id |
      | 1         | 2        |
    And there are Scratch remix relations:
      | scratch_parent_id | catrobat_child_id |
      | 12345             | 1                 |

  Scenario: Get remix graph without accept header
    Given I have a request header "HTTP_ACCEPT" with value "invalid"
    And I request "GET" "/api/projects/1/remix-graph"
    Then the response status code should be "406"

  Scenario: Get remix graph for non-existing project returns 404
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/999/remix-graph"
    Then the response status code should be "404"

  Scenario: Get remix graph includes nodes, edges and thumbnail urls
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/1/remix-graph"
    Then the response status code should be "200"
    And the response should be in json format
    And the client response should contain "projectCount"
    And the client response should contain "scratchCount"
    And the client response should contain "remixCount"
    And the client response should contain "catrobat"
    And the client response should contain "scratch"
    And the client response should contain "thumbnail-card@1x.webp"
    And the client response should contain "not_available.png"
    And the client response should contain "scratch_12345"
    And the client response should contain "catrobat_1"

  Scenario: Get remix graph for project with no remix relations returns single node
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/3/remix-graph"
    Then the response status code should be "200"
    And the response should be in json format
    And the client response should contain "catrobat_3"
    And the client response should contain "project 3"
    And the client response should contain "Catrobat"

  Scenario: Get remix graph hides not-for-kids thumbnails
    Given the not-for-kids status of project "3" is set to "1"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/3/remix-graph"
    Then the response status code should be "200"
    And the client response should contain "catrobat_3"
    And the client response should contain "not_available.png"
    And the client response should not contain "thumbnail-card@1x.webp"

  Scenario: Get remix graph returns correct node structure
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/2/remix-graph"
    Then the response status code should be "200"
    And the response should be in json format
    And the client response should contain "project 2"
    And the client response should contain "User1"
    And the client response should contain "thumbnailUrl"

  Scenario: Get remix graph includes cache control header
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/1/remix-graph"
    Then the response status code should be "200"
    And the response Header should contain the key "Cache-Control" with the value 'no-store, private'

  Scenario Outline: Hidden and moderated projects are unavailable nodes except for their owner and admins, debug builds stay listed
    Given there are admins:
      | name  |
      | Admin |
    And there are projects:
      | id | name           | owned by | visible | debug |
      | 4  | secret project | User1    | false   | false |
      | 5  | flagged remix  | User1    | true    | false |
      | 6  | debug remix    | User1    | true    | true  |
    And the projects are auto-hidden:
      | id |
      | 5  |
    And there are forward remix relations:
      | ancestor_id | descendant_id | depth |
      | 1           | 4             | 1     |
      | 4           | 4             | 0     |
      | 1           | 5             | 1     |
      | 5           | 5             | 0     |
      | 1           | 6             | 1     |
      | 6           | 6             | 0     |
    And I use a valid JWT Bearer token for "<viewer>"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/1/remix-graph"
    Then the response status code should be "200"
    And the client response should contain "catrobat_4"
    And the client response should contain "catrobat_5"
    And the client response should contain "catrobat_6"
    And the client response should <see> "secret project"
    And the client response should <see> "flagged remix"
    And the client response should contain "debug remix"

    Examples:
      | viewer   | see         |
      | Catrobat | not contain |
      | User1    | contain     |
      | Admin    | contain     |
