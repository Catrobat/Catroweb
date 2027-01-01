@api @user
Feature: Read what belongs to an account that is not public

  Suspended, disabled and consent-pending or revoked accounts are left out of the user lists.
  Their profile, and what belongs to it, can't be read by the id of the user either.

  Background:
    Given there are users:
      | id | name      | enabled | profile_hidden | consent_status |
      | 1  | Catrobat  | true    | false          | not_required   |
      | 2  | Suspended | true    | true           | not_required   |
      | 3  | Disabled  | false   | false          | not_required   |
      | 4  | Pending   | true    | false          | pending        |
      | 5  | Revoked   | true    | false          | revoked        |
    And there are users:
      | id | name  | role       |
      | 6  | Admin | ROLE_ADMIN |
    And I have a request header "HTTP_ACCEPT" with value "application/json"

  Scenario Outline: Other users get a 404
    Given I use a valid JWT Bearer token for "Catrobat"
    When I request "GET" "/api/users/<id>"
    Then the response status code should be "404"
    When I request "GET" "/api/users/<id>/achievements"
    Then the response status code should be "404"
    When I request "GET" "/api/users/<id>/followers"
    Then the response status code should be "404"
    When I request "GET" "/api/users/<id>/studios"
    Then the response status code should be "404"
    When I request "GET" "/api/projects/user/<id>"
    Then the response status code should be "404"
    When I request "POST" "/api/users/<id>/follow"
    Then the response status code should be "404"

    Examples:
      | id |
      | 2  |
      | 3  |
      | 4  |
      | 5  |

  Scenario Outline: Admins and the user can read it (a disabled user can't log in)
    Given I use a valid JWT Bearer token for "<viewer>"
    When I request "GET" "/api/users/<id>"
    Then the response status code should be "200"
    When I request "GET" "/api/users/<id>/achievements"
    Then the response status code should be "200"
    When I request "GET" "/api/users/<id>/followers"
    Then the response status code should be "200"
    When I request "GET" "/api/users/<id>/studios"
    Then the response status code should be "200"
    When I request "GET" "/api/projects/user/<id>"
    Then the response status code should be "200"

    Examples:
      | viewer    | id |
      | Admin     | 2  |
      | Admin     | 3  |
      | Admin     | 4  |
      | Admin     | 5  |
      | Suspended | 2  |
      | Pending   | 4  |
      | Revoked   | 5  |

  Scenario: The sitemap only lists profiles that everybody can open
    When I request "GET" "/sitemap.users.xml"
    Then the response status code should be "200"
    And the client response should contain "/app/user/1<"
    And the client response should not contain "/app/user/2<"
    And the client response should not contain "/app/user/3<"
    And the client response should not contain "/app/user/4<"
    And the client response should not contain "/app/user/5<"

  Scenario: Everybody can read what belongs to a public account
    When I request "GET" "/api/users/1/achievements"
    Then the response status code should be "200"
    When I request "GET" "/api/projects/user/1"
    Then the response status code should be "200"
