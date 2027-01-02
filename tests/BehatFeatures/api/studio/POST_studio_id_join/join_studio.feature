@api @studio
Feature: Join a studio

  Background:
    Given there are users:
      | id | name   |
      | 1  | Admin  |
      | 2  | User1  |
    And there are studios:
      | id | name    | description  | is_public |
      | 1  | Studio1 | Test studio  | true      |
    And there are studio users:
      | id | user  | studio_name | role  |
      | 1  | Admin | Studio1     | admin |

  Scenario: Unauthenticated user cannot join
    When I POST "/api/studios/1/join"
    Then the response status code should be "401"

  Scenario: Authenticated user joins a public studio
    Given I use a valid JWT Bearer token for "User1"
    When I POST "/api/studios/1/join"
    Then the response status code should be "200"

  Scenario: Joining a public studio is recorded in the activities under the person who joined
    Given I use a valid JWT Bearer token for "User1"
    When I POST "/api/studios/1/join"
    Then the response status code should be "200"
    Given I use a valid JWT Bearer token for "Admin"
    When I GET "/api/studios/1/activities"
    Then the response status code should be "200"
    And the client response should contain "User1"

  Scenario: Already a member gets conflict
    Given I use a valid JWT Bearer token for "Admin"
    When I POST "/api/studios/1/join"
    Then the response status code should be "409"

  Scenario: Join non-existent studio returns 404
    Given I use a valid JWT Bearer token for "User1"
    When I POST "/api/studios/nonexistent/join"
    Then the response status code should be "404"

  Scenario: Join private studio creates pending request
    Given there are studios:
      | id | name           | description    | is_public |
      | 2  | Private Studio | Private studio | false     |
    And there are studio users:
      | id | user  | studio_name    | role  |
      | 3  | Admin | Private Studio | admin |
    Given I use a valid JWT Bearer token for "User1"
    When I POST "/api/studios/2/join"
    Then the response status code should be "200"

  Scenario: Joining a private studio with a pending request returns conflict
    Given there are studios:
      | id | name           | description    | is_public |
      | 2  | Private Studio | Private studio | false     |
    And there are studio users:
      | id | user  | studio_name    | role  |
      | 3  | Admin | Private Studio | admin |
    And there are studio join requests:
      | User  | Studio         | Status  |
      | User1 | Private Studio | pending |
    Given I use a valid JWT Bearer token for "User1"
    When I POST "/api/studios/2/join"
    Then the response status code should be "409"

  Scenario: Joining a private studio after a declined request returns conflict
    Given there are studios:
      | id | name           | description    | is_public |
      | 2  | Private Studio | Private studio | false     |
    And there are studio users:
      | id | user  | studio_name    | role  |
      | 3  | Admin | Private Studio | admin |
    And there are studio join requests:
      | User  | Studio         | Status   |
      | User1 | Private Studio | declined |
    Given I use a valid JWT Bearer token for "User1"
    When I POST "/api/studios/2/join"
    Then the response status code should be "409"

  Scenario: Joining a public studio removes a leftover join request
    Given there are studio join requests:
      | User  | Studio  | Status  |
      | User1 | Studio1 | pending |
    And I use a valid JWT Bearer token for "User1"
    When I POST "/api/studios/1/join"
    Then the response status code should be "200"
    When I request "GET" "/api/studios/1"
    Then the response status code should be "200"
    And the client response should contain "is_member"
    And the client response should not contain "pending"
