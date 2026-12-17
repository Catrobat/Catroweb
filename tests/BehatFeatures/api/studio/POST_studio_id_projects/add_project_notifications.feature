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
