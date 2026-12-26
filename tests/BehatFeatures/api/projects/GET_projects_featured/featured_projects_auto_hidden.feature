@api @projects
Feature: Featured projects hidden by moderation are not listed

  Background:
    Given there are users:
      | id | name  |
      | 1  | Owner |
    And there are projects:
      | id | name        | owned by | auto_hidden |
      | 1  | visible one | Owner    | false       |
      | 2  | hidden one  | Owner    | true        |
      | 3  | visible two | Owner    | false       |
    And there are flavors:
      | id | name       |
      | 1  | pocketcode |
    And following projects are featured:
      | name        | active | priority | ios_only | flavor     |
      | visible one | 1      | 3        | no       | pocketcode |
      | hidden one  | 1      | 2        | no       | pocketcode |
      | visible two | 1      | 1        | no       | pocketcode |

  Scenario: A featured project hidden by moderation disappears from the featured list
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/featured"
    Then the response status code should be "200"
    And the response should contain featured projects in the following order:
      | Name        |
      | visible one |
      | visible two |

  Scenario: Pagination still reports the remaining visible project
    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/featured/?limit=1"
    Then the response status code should be "200"
    And the response should contain featured projects in the following order:
      | Name        |
      | visible one |
    And the client response should contain "has_more"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/featured/?limit=1"
    Then the response status code should be "200"
    And the response should contain featured projects in the following order:
      | Name        |
      | visible two |
