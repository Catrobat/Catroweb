@api
Feature: Comment messages have a maximum length

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name     | owned by |
      | 1  | project1 | Catrobat |
    And there are studios:
      | id | name    | description | is_public | allow_comments |
      | 1  | Studio1 | Test studio | true      | true           |
    And there are studio users:
      | id | user     | studio_name | role  |
      | 1  | Catrobat | Studio1     | admin |

  Scenario Outline: A comment of 5000 characters is accepted
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a JSON request body with a "message" of 5000 characters
    When I POST "<url>"
    Then the response status code should be "201"

    Examples:
      | url                      |
      | /api/projects/1/comments |
      | /api/studios/1/comments  |

  # The spec's maxLength rejects this in the generated controller, before the handler runs
  Scenario Outline: A comment of 5001 characters is rejected
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a JSON request body with a "message" of 5001 characters
    When I POST "<url>"
    Then the response status code should be "422"
    And the JSON response field "error.details.0.field" should be '"message"'
    And the client response should contain "This value is too long"

    Examples:
      | url                      |
      | /api/projects/1/comments |
      | /api/studios/1/comments  |
