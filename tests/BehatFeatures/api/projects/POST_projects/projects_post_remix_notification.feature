@api @projects @post @remixes @notifications
Feature: Owners are told about public remixes of their projects by other users

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
      | 2  | User     |
    And there are projects:
      | id | name      | owned by |
      | 1  | project 1 | Catrobat |

  Scenario: A public remix by somebody else notifies the owner of the original
    Given I have a project with "name" set to "my remix" and "url" set to "/app/project/1"
    And user "User" uploads this generated project
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/notifications?type=remix"
    Then the response status code should be "200"
    And the client response should contain "my remix"
    When I request "GET" "/api/notifications/count"
    Then the response status code should be "200"
    And the JSON response field "remix" should be '1'

  Scenario: Remixing your own project does not leave an unread notification
    Given I have a project with "name" set to "my remix" and "url" set to "/app/project/1"
    And user "Catrobat" uploads this generated project
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/notifications/count"
    Then the response status code should be "200"
    And the JSON response field "total" should be '0'

  Scenario: The owner of the original is not told about a private remix
    Given I have a project with "name" set to "my remix" and "url" set to "/app/project/1"
    And I have a parameter "private" with value "true"
    And user "User" uploads this generated project
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/notifications?type=remix"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[]'

  Scenario: The owner of the original is not told about a remix uploaded from a debug build of the app
    Given I have a project with "name" set to "my remix", "url" set to "/app/project/1" and "applicationBuildType" set to "debug"
    And user "User" uploads this generated project, ID "2"
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/projects/2"
    Then the response status code should be "404"
    When I request "GET" "/api/notifications?type=remix"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[]'
    When I request "GET" "/api/notifications/count"
    Then the response status code should be "200"
    And the JSON response field "remix" should be '0'

  Scenario: The owner of the original is not told about a remix that moderation hides during the upload
    Given I have a project with "name" set to "my remix 18+" and "url" set to "/app/project/1"
    And user "User" uploads this generated project, ID "2"
    And the project "2" should be hidden
    And I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    When I request "GET" "/api/notifications?type=remix"
    Then the response status code should be "200"
    And the JSON response field "data" should be '[]'
