@api @moderation
Feature: An approved appeal counts, also if the owner is banned at that time

  Background:
    Given there are users:
      | id | name     |
      | 1  | Uploader |
      | 2  | Reporter |
    And the users are created at:
      | name     | created_at          |
      | Reporter | 2024-01-01 12:00:00 |
    And there are admins:
      | name  |
      | Admin |
    And there are projects:
      | id | name     | owned by |
      | 1  | Reported | Uploader |
      | 2  | Other    | Uploader |

  Scenario: The project is visible again once the ban is lifted
    # Accepting the report hides the project and bans its owner, which hides the other project
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "Reporter"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/projects/1/report"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "accept"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"
    And the project "Reported" should be hidden
    And the project "Other" should be hidden
    # The appeal for the project is approved, but nothing of a banned user is shown
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000002"
    And I use a valid JWT Bearer token for "Uploader"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Not spam"}
      """
    When I request "POST" "/api/projects/1/appeal"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "approve"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000002/resolve"
    Then the response status code should be "200"
    And the project "Reported" should be hidden
    # The appeal for the account lifts the ban
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000003"
    And I use a valid JWT Bearer token for "Uploader"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Wrongly banned"}
      """
    When I request "POST" "/api/users/1/appeal"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "approve"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000003/resolve"
    Then the response status code should be "200"
    And the project "Other" should be visible
    And the project "Reported" should be visible

  Scenario: Without an approved appeal of its own, the project stays hidden after the ban
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000001"
    And I use a valid JWT Bearer token for "Reporter"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"category": "spam"}
      """
    When I request "POST" "/api/projects/1/report"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "accept"}
      """
    When I request "PUT" "/api/moderation/reports/00000000-0000-0000-0000-000000000001/resolve"
    Then the response status code should be "200"
    Given the next Uuid Value will be "00000000-0000-0000-0000-000000000003"
    And I use a valid JWT Bearer token for "Uploader"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"reason": "Wrongly banned"}
      """
    When I request "POST" "/api/users/1/appeal"
    Then the response status code should be "201"
    Given I use a valid JWT Bearer token for "Admin"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"action": "approve"}
      """
    When I request "PUT" "/api/moderation/appeals/00000000-0000-0000-0000-000000000003/resolve"
    Then the response status code should be "200"
    And the project "Other" should be visible
    And the project "Reported" should be hidden
