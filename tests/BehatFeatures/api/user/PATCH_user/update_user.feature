@api @user
Feature: Update user

  Background:
    Given there are users:
      | name      | password | id | verified | profile_hidden |
      | Catrobat  | 12345    | 1  | true     | false          |
      | User1     | vwxyz    | 2  | false    | false          |
      | NewUser   | 54321    | 3  | true     | false          |
      | Catroweb  | 54321    | 4  | false    | false          |
      | Suspended | 54321    | 5  | true     | true           |
    And I wait 500 milliseconds

  Scenario: Update user with dry_run option
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": true,
        "username": "User2"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"

  Scenario: Update user username
    Given I use a valid JWT Bearer token for "NewUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "username": "User2"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And the following users exist in the database:
      | name  |
      | User2 |
    And the user "NewUser" should not exist

  Scenario: The projects of a renamed user are found under the new username only
    Given there are projects:
      | id        | name     | owned by |
      | qysm-rhwt | Galaxies | NewUser  |
    And I wait for the search index to be updated
    And I use a valid JWT Bearer token for "NewUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "username": "Renamed"
      }
    """
    When I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    When I wait for the search index to be updated
    And I use a valid JWT Bearer token for "Renamed"
    And I have a parameter "query" with value "Renamed"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    And the response should contain projects in the following order:
      | Name     |
      | Galaxies |
    When I have a parameter "query" with value "NewUser"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    And I should get the json object:
    """
      {
        "data": [],
        "has_more": false
      }
    """

  Scenario: Update user username with an existing username
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "username": "Catroweb"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "username", "message": "Username already in use"}
          ]
        }
      }
    """

  Scenario: Update user username with a link
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "username": "youtube.com/@mychannel"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "username", "message": "Username must not contain a link"}
          ]
        }
      }
    """

  Scenario: Update user with invalid username
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "username": "Scratch: admin"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "username", "message": "Username invalid"}
          ]
        }
      }
    """

  Scenario: Update user with a too long about me
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have a JSON request body with a "about" of 70000 characters
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "about", "message": "\"About me\" is too long"}
          ]
        }
      }
    """

  Scenario: Update user with a too long currently working on
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "currently_working_on": "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "currently_working_on", "message": "\"Currently working on\" is too long"}
          ]
        }
      }
    """

  Scenario: Update user password
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "current_password": "12345",
        "password": "123456"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And the following users exist in the database:
      | name     | password |
      | Catrobat | 123456   |

  Scenario: Changing the password rejects access tokens issued before the change
    Given I use a JWT Bearer token for "Catrobat" issued 60 seconds ago
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "current_password": "12345",
        "password": "123456"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    When I request "GET" "/api/users/me"
    Then the response code should be "401"
    When I use a valid JWT Bearer token for "Catrobat"
    And I request "GET" "/api/users/me"
    Then the response code should be "200"

  Scenario: Access tokens keep working when the profile changes without a new password
    Given I use a JWT Bearer token for "NewUser" issued 60 seconds ago
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "about": "Still me"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    When I request "GET" "/api/users/me"
    Then the response code should be "200"

  Scenario: Update user password without current password
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "password": "123456"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "current_password", "message": "Current password is missing"}
          ]
        }
      }
    """

  Scenario: Update user password with invalid password
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "current_password": "12345",
        "password": ""
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "password", "message": "Password cannot be empty"}
          ]
        }
      }
    """

  Scenario: Update user email
    Given I use a valid JWT Bearer token for "Catroweb"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "current_password": "54321",
        "email": "user@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And user "Catroweb" with email "user@catrobat.at" should exist

  Scenario: Update user email without current password
    Given I use a valid JWT Bearer token for "Catroweb"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "email": "user@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "current_password", "message": "Current password is missing"}
          ]
        }
      }
    """
    And user "Catroweb" with email "Catroweb@catrobat.at" should exist

  Scenario: Update user email with a wrong current password
    Given I use a valid JWT Bearer token for "Catroweb"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "current_password": "wrong-password",
        "email": "user@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "current_password", "message": "Current password is wrong"}
          ]
        }
      }
    """
    And user "Catroweb" with email "Catroweb@catrobat.at" should exist

  Scenario: An account made by an OAuth sign-in can change the email without a password
    Given there are users:
      | name      | id | oauth_user |
      | OAuthUser | 6  | true       |
    And I use a valid JWT Bearer token for "OAuthUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "email": "oauth-new@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And user "OAuthUser" with email "oauth-new@catrobat.at" should exist

  Scenario: Update user with invalid email
    Given I use a valid JWT Bearer token for "Catroweb"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "current_password": "54321",
        "email": "catroweb"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "email", "message": "Email invalid"}
          ]
        }
      }
    """

  Scenario: Update user email with an existing email
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": false,
        "current_password": "12345",
        "email": "User1@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "email", "message": "Email already in use"}
          ]
        }
      }
    """

  Scenario: Update user with invalid JWT Bearer token should return 401 status code
    Given I use an invalid JWT Bearer token
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": true,
        "username": "User2"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "401"

  Scenario: Update user with expired JWT Bearer token should return 401 status code
    Given I use an invalid JWT authorization header for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": true,
        "username": "User2"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "401"

  Scenario: Update user without setting content-type header should return 415 status code
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "dry_run": true,
        "username": "User2"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "415"

  Scenario: Update email with invalid TLD
    Given I use a valid JWT Bearer token for "Catroweb"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "current_password": "54321",
        "email": "user@catrobat.invalid"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "email", "message": "Email invalid"}
          ]
        }
      }
    """

  Scenario: Update any properties but the email, must not change the verification status
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "username": "new"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And the user "new" should have a verification status of "true"
    And the user "new" should have a verification email requested at "null"

  Scenario: Updating the email, must change the verification status and resend verification email
    Given I use a valid JWT Bearer token for "Catrobat"
    And the current time is "01.08.2014 14:00"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "current_password": "12345",
        "email": "new@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And the user "Catrobat" should have a verification status of "false"
    And the user "Catrobat" should have a verification email requested at "1406901600"

  Scenario: Changing only the case of the email keeps the account verified
    Given I use a valid JWT Bearer token for "Catrobat"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "email": "catrobat@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And user "Catrobat" with email "catrobat@catrobat.at" should exist
    And the user "Catrobat" should have a verification status of "true"
    And the user "Catrobat" should have a verification email requested at "null"

  Scenario: Changing only the case of the email sends an unverified user a new verification email
    Given I use a valid JWT Bearer token for "User1"
    And the current time is "01.08.2014 14:00"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "email": "user1@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"
    And the user "User1" should have a verification status of "false"
    And the user "User1" should have a verification email requested at "1406901600"

  Scenario: An unverified user can still fix the email
    Given I use a valid JWT Bearer token for "User1"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "current_password": "vwxyz",
        "email": "fixed@catrobat.at"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "204"

  Scenario: A suspended user cannot update the profile
    Given I use a valid JWT Bearer token for "Suspended"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "CONTENT_TYPE" with value "application/json"
    And I have the following JSON request body:
    """
      {
        "username": "Renamed"
      }
    """
    And I request "PATCH" "/api/users/me"
    Then the response code should be "403"
    And the client response should contain "Your account has been suspended."
    And the user "Renamed" should not exist
