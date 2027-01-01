@api @studio
Feature: Studio members only hear about added projects they can open

  Background:
    Given there are users:
      | id | name   |
      | 1  | Admin  |
      | 2  | Member |
    And there are projects:
      | id | name       | owned by | private | auto_hidden |
      | 1  | MyPublic   | Member   | false   | false       |
      | 2  | MyPrivate  | Member   | true    | false       |
      | 3  | MyReported | Member   | false   | true        |
    And there are studios:
      | id | name    | description | is_public |
      | 1  | Studio1 | Test studio | true      |
    And there are studio users:
      | id | user   | studio_name | role   |
      | 1  | Admin  | Studio1     | admin  |
      | 2  | Member | Studio1     | member |

  Scenario: Private and hidden projects are not announced, public ones are
    Given I use a valid JWT Bearer token for "Member"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"project_ids": ["1", "2", "3"]}
      """
    When I POST "/api/studios/1/batch-add-projects"
    Then the response status code should be "200"
    And the JSON response field "added" should be '["1","2","3"]'
    Given I use a valid JWT Bearer token for "Admin"
    When I request "GET" "/api/notifications?type=studio"
    Then the response status code should be "200"
    And the client response should contain "MyPublic"
    And the client response should not contain "MyPrivate"
    And the client response should not contain "MyReported"

  Scenario: Minors are not told about not-for-kids projects of others
    Given there are users:
      | id | name | is_minor | consent_status | parent_email       |
      | 3  | Kid  | true     | granted        | parent@example.com |
    And there are studio users:
      | id | user | studio_name | role   |
      | 3  | Kid  | Studio1     | member |
    And there are projects:
      | id | name      | owned by | not_for_kids |
      | 4  | ForAdults | Member   | 1            |
      | 5  | KidsOwn   | Kid      | 1            |
    And I use a valid JWT Bearer token for "Member"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"project_ids": ["1", "4", "5"]}
      """
    When I POST "/api/studios/1/batch-add-projects"
    Then the JSON response field "added" should be '["1","4","5"]'
    Given I use a valid JWT Bearer token for "Kid"
    When I request "GET" "/api/notifications?type=studio"
    Then the client response should contain "MyPublic"
    And the client response should contain "KidsOwn"
    And the client response should not contain "ForAdults"
    Given I use a valid JWT Bearer token for "Admin"
    When I request "GET" "/api/notifications?type=studio"
    Then the client response should contain "ForAdults"

  Scenario: Only the owner is told about a project whose files are missing
    Given there are users:
      | id | name  |
      | 3  | Owner |
    And there are studio users:
      | id | user  | studio_name | role   |
      | 3  | Owner | Studio1     | member |
    And there are projects:
      | id | name      | owned by | has_missing_files |
      | 4  | LostFiles | Owner    | true              |
    And I use a valid JWT Bearer token for "Member"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
      """
      {"project_ids": ["1", "4"]}
      """
    When I POST "/api/studios/1/batch-add-projects"
    Then the JSON response field "added" should be '["1","4"]'
    Given I use a valid JWT Bearer token for "Owner"
    When I request "GET" "/api/notifications?type=studio"
    Then the client response should contain "LostFiles"
    Given I use a valid JWT Bearer token for "Admin"
    When I request "GET" "/api/notifications?type=studio"
    Then the client response should contain "MyPublic"
    And the client response should not contain "LostFiles"
