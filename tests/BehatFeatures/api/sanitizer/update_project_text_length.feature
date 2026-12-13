@api @sanitizer
Feature: Project texts are checked against their length limits after redaction

  Background:
    Given there are users:
      | name     |
      | Catrobat |
    And there are projects:
      | id | name        | description   | owned by |
      | 1  | Project One | First project | Catrobat |

  Scenario: An email address in an updated project name is redacted
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "name": "Mail me at x@y.io"
      }
    """
    And I request "PATCH" "/api/projects/1"
    Then the response code should be "204"
    And the following projects exist in the database:
      | id | name                         |
      | 1  | Mail me at [contact removed] |

  Scenario: A name within the limit that redaction makes too long is rejected
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "name": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa x@y.io"
      }
    """
    And I request "PATCH" "/api/projects/1"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "name", "message": "Name too long"}
          ]
        }
      }
    """
    And the following projects exist in the database:
      | id | name        | description   |
      | 1  | Project One | First project |
