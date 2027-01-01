Feature: A deactivated media file is only there for media admins

  Background:
    Given there are admins:
      | name  | password | email                | id | role             |
      | Admin | 123456   | admin@pocketcode.org | 1  | ROLE_MEDIA_ADMIN |
    And there are users:
      | name | password | id |
      | User | 123456   | 2  |
    And there are media categories:
      | id                                   | name                           | priority |
      | 550e8400-e29b-41d4-a716-446655440001 | media_library.category.animals | 10       |
    And there are media assets:
      | id                                   | name      | extension | file_type | category                             | active |
      | 650e8400-e29b-41d4-a716-446655440001 | Dog Image | png       | IMAGE     | 550e8400-e29b-41d4-a716-446655440001 | 0      |
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  Scenario: Visitors and users don't get it
    When I request "GET" "/api/media/assets/650e8400-e29b-41d4-a716-446655440001"
    Then the response status code should be "404"
    Given I use a valid JWT Bearer token for "User"
    When I request "GET" "/api/media/assets/650e8400-e29b-41d4-a716-446655440001"
    Then the response status code should be "404"

  Scenario: A media admin gets it
    Given I use a valid JWT Bearer token for "Admin"
    When I request "GET" "/api/media/assets/650e8400-e29b-41d4-a716-446655440001"
    Then the response status code should be "200"
    And the client response should contain "Dog Image"
