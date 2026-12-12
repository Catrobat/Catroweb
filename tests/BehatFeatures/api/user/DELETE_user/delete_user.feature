@api @user
Feature: Delete logged in user

  Background:
    Given there are users:
      | name     | password | id |
      | Catrobat | 12345    | 1  |
      | User1    | vwxyz    | 2  |
      | NewUser  | 54321    | 3  |
      | Catroweb | 54321    | 4  |
    And there are followers:
      | name     | following       |
      | Catrobat | User1, Catroweb |
      | NewUser  | Catrobat        |
      | Catroweb | User1, NewUser  |
    And there are projects:
      | id        | name     | owned by | version | private | visible |
      | isxs-adkt | Webteam  | Catroweb | 0.8.5   | false   | true    |
      | tvut-irkw | Catroweb | NewUser  | 0.8.5   | false   | true    |
    And I wait 500 milliseconds

  Scenario: Delete logged in user
    Given I use a valid JWT Bearer token for "Catrobat"
    And I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    And the user "Catrobat" should not exist

  Scenario: Deleting the account revokes all its refresh sessions
    Given user "Catrobat" has refresh sessions "first-session,second-session"
    And I use a valid JWT Bearer token for "Catrobat"
    And I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    And user "Catrobat" should have "0" refresh sessions

  Scenario: Delete user without JWT Bearer token should return 401 status code
    And I request "DELETE" "/api/users/me"
    Then the response status code should be "401"

  Scenario: Delete user with invalid JWT Bearer token should return 401 status code
    Given I use an invalid JWT Bearer token
    And I request "DELETE" "/api/users/me"
    Then the response status code should be "401"

  Scenario: Delete user with expired JWT Bearer token should return 401 status code
    Given I use an invalid JWT authorization header for "Catroweb"
    And I request "DELETE" "/api/users/me"
    Then the response status code should be "401"
