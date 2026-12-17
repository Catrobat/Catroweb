@api @studio
Feature: A studio keeps its members and bans when one of its admins deletes their account

  Background:
    Given there are users:
      | id | name   |
      | 1  | Admin  |
      | 2  | Helper |
      | 3  | Pupil  |
      | 4  | Banned |
    And there are studios:
      | id | name          | description    | is_public |
      | 1  | PublicStudio  | Test studio    | true      |
      | 2  | PrivateStudio | Private studio | false     |
    And there are studio users:
      | id | user   | studio_name   | role  | created_on          |
      | 1  | Admin  | PublicStudio  | admin | 2026-01-01 12:00:00 |
      | 3  | Admin  | PrivateStudio | admin | 2026-01-01 12:00:00 |
      | 4  | Helper | PrivateStudio | admin | 2026-01-02 12:00:00 |

  Scenario: Who joined a public studio stays in it
    Given I use a valid JWT Bearer token for "Pupil"
    And I POST "/api/studios/1/join"
    And the response status code should be "200"
    And there are studio users:
      | id | user   | studio_name  | role  |
      | 2  | Helper | PublicStudio | admin |
    And I use a valid JWT Bearer token for "Admin"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Helper"
    When I GET "/api/studios/1/members"
    Then the response status code should be "200"
    And the client response should contain "Pupil"
    And the client response should contain "Helper"
    And the client response should not contain "Admin"

  Scenario: Who was let into a private studio stays in it
    Given there are studio join requests:
      | id                                   | User  | Studio        | Status  |
      | 00000000-0000-0000-0000-000000000101 | Pupil | PrivateStudio | pending |
    And I use a valid JWT Bearer token for "Admin"
    And I POST "/api/studios/2/join-requests/00000000-0000-0000-0000-000000000101/accept"
    And the response status code should be "200"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Pupil"
    When I GET "/api/studios/2/members"
    Then the response status code should be "200"
    And the client response should contain "Pupil"

  Scenario: A ban is not lifted
    Given I use a valid JWT Bearer token for "Banned"
    And I POST "/api/studios/1/join"
    And the response status code should be "200"
    And there are studio users:
      | id | user   | studio_name  | role  |
      | 2  | Helper | PublicStudio | admin |
    And I use a valid JWT Bearer token for "Helper"
    And I POST "/api/studios/1/members/4/ban"
    And the response status code should be "204"
    And I use a valid JWT Bearer token for "Admin"
    When I request "DELETE" "/api/users/me"
    Then the response status code should be "204"
    Given I use a valid JWT Bearer token for "Banned"
    When I POST "/api/studios/1/join"
    Then the response status code should be "403"
