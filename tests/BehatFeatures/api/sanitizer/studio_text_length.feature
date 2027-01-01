@api @sanitizer
Feature: Studio texts are checked against their length limits after redaction

  Background:
    Given there are users:
      | id | name        | password |
      | 1  | StudioAdmin | 123456   |
    And there are studios:
      | id | name        | description      |
      | 1  | Cool Studio | cool description |
    And there are studio users:
      | id | user        | studio_id | role  |
      | 1  | StudioAdmin | 1         | admin |

  Scenario: An email address in a new studio name is redacted
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value             |
      | name        | Mail me at x@y.io |
      | description | -                 |
    And I request "POST" "/api/studios"
    Then the response status code should be "201"
    And the client response should contain "Mail me at [contact removed]"

  Scenario: A new studio name within the limit that redaction makes too long is rejected
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value |
      | name        | aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa x@y.io |
      | description | -     |
    And I request "POST" "/api/studios"
    Then the response status code should be "422"
    And the client response should contain "Name too long"

  Scenario: An updated studio name within the limit that redaction makes too long is rejected
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name | value |
      | name | aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa x@y.io |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And the client response should contain "Name too long"
