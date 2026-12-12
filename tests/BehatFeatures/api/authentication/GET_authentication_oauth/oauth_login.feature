@api @authentication
Feature: Oauth login should validate id tokens

  Background:
    Given there are users:
      | id | name     | password |
      | 1  | Catrobat | 123456   |

  Scenario: Invalid google id token should return an error
    Given I have the following JSON request body:
    """
      {
        "id_token": "ee.ee.ee",
        "resource_owner": "google"
      }
    """
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "POST" "/api/authentication/oauth"
    Then the response status code should be "401"

  Scenario: Invalid apple id token should return an error
    Given I have the following JSON request body:
    """
      {
        "id_token": "ee.ee.ee",
        "resource_owner": "apple"
      }
    """
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "POST" "/api/authentication/oauth"
    Then the response status code should be "401"

  Scenario: Facebook is not an accepted resource owner
    Given I have the following JSON request body:
    """
      {
        "id_token": "ee.ee.ee",
        "resource_owner": "facebook"
      }
    """
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "POST" "/api/authentication/oauth"
    Then the response status code should be "422"

  Scenario: Invalid resource owner should return an error
    Given I have the following JSON request body:
    """
      {
        "id_token": "ee.ee.ee",
        "resource_owner": "test"
      }
    """
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "POST" "/api/authentication/oauth"
    Then the response status code should be "422"
    And I should get the json object:
    """
     {
     }
    """

  Scenario: Request with missing params should return an error
    Given I have the following JSON request body:
    """
      {
        "id_token": "ee.ee.ee",
      }
    """
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "POST" "/api/authentication/oauth"
    Then the response status code should be "400"

