@api @studio
Feature: Updating an existing studio

  Background:
    Given there are users:
      | id | name        | password |
      | 1  | StudioAdmin | 123456   |
      | 2  | Member      | 123456   |
    And there are studios:
      | id | name           | description           |
      | 1  | Cool Studio    | cool description      |
      | 2  | Another Studio | nothing to see here.. |
    And there are studio users:
      | id | user        | studio_id | role   |
      | 1  | StudioAdmin | 1         | admin  |
      | 2  | Member      | 1         | member |

  Scenario: Updating a non-existent studio returns 404
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value               |
      | description | Updated description |
    And I request "PATCH" "/api/studios/nonexistent"
    Then the response status code should be "404"

  Scenario: An request with missing jwt token should result in an error
    When I request "PATCH" "/api/studios/1"
    Then the response status code should be "401"

  Scenario: An request with an invalid jwt token should result in an error
    Given I use an invalid JWT Bearer token
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "401"

  Scenario: Updating a studio with a name that's too short should result in an error
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value |
      | name        | <3    |
      | description | -     |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "name", "message": "Name too short"}
          ]
        }
      }
    """

  Scenario: Updating a studio with a name and description that are too long should result in an error
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
      | name        | more than 180: ----------------------------------------------------------------------------------------------------------------------------------------------------------------------                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                   |
      | description | more than 3000: --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "name", "message": "Name too long"},
            {"field": "description", "message": "Description too long"}
          ]
        }
      }
    """

  Scenario: Trying to update a studio with an already existing name should result in an error
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value            |
      | name        | Another studio   |
      | description | with description |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "name", "message": "Name already in use"}
          ]
        }
      }
    """

  Scenario: Only Admins are allowed to update a studio
    Given I use a valid JWT Bearer token for "Member"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value               |
      | description | Updated description |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "403"

  Scenario: Updating a studio with a single valid fields should succeed
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value               |
      | description | Updated description |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And I should get the json object:
    """
      {
        "id": "1",
        "name": "Cool Studio",
        "description": "Updated description",
        "is_public": true,
        "enable_comments": true,
        "members_count": 2,
        "projects_count": 0,
        "activities_count": 2,
        "comments_count": 0
      }
    """

  Scenario: Updating a studio with multiple valid fields should succeed
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value               |
      | name        | Updated Studio      |
      | description | Updated description |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And I should get the json object:
    """
      {
        "id": "1",
        "name": "Updated Studio",
        "description": "Updated description",
        "is_public": true,
        "enable_comments": true,
        "members_count": 2,
        "projects_count": 0,
        "activities_count": 2,
        "comments_count": 0
      }
    """

  Scenario: Updating a studio with the current name should do nothing
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name | value       |
      | name | Cool Studio |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And I should get the json object:
    """
      {
        "id": "1",
        "name": "Cool Studio",
        "description": "cool description",
        "is_public": true,
        "enable_comments": true,
        "members_count": 2,
        "projects_count": 0,
        "activities_count": 2,
        "comments_count": 0
      }
    """

  Scenario: Renaming a studio to a new spelling of its own name should succeed
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name | value       |
      | name | COOL STUDIO |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And the client response should contain "COOL STUDIO"

  Scenario: Updating a studio with all fields should succeed
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name            | value               |
      | name            | Updated Studio      |
      | description     | Updated description |
      | is_public       | false               |
      | enable_comments | false               |
    And I add the file "galaxy.jpg" from path "Studio" as "image_file"
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And I should get the json object:
    """
      {
        "id": "1",
        "name": "Updated Studio",
        "description": "Updated description",
        "is_public": false,
        "enable_comments": false,
        "cover": {
          "thumb": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"},
          "card": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"},
          "detail": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"}
        },
        "members_count": 2,
        "projects_count": 0,
        "activities_count": 2,
        "comments_count": 0
      }
    """

  Scenario Outline: A valid cover image is accepted whatever its file extension is
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I add the file "galaxy.jpg" from path "Studio" as "image_file" with the client name "<client_name>"
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And the client response should contain "-thumb@1x.webp"

    Examples:
      | client_name |
      | photo.jfif  |
      | photo.jpe   |
      | photo       |

  Scenario: Updating an image should delete the old image from the server
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I add the file "galaxy.jpg" from path "Studio" as "image_file"
    And the current time is "30.08.2024 12:00"
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And I should get the json object:
    """
      {
        "id": "1",
        "name": "Cool Studio",
        "description": "cool description",
        "is_public": true,
        "enable_comments": true,
        "cover": {
          "thumb": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"},
          "card": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"},
          "detail": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"}
        },
        "members_count": 2,
        "projects_count": 0,
        "activities_count": 2,
        "comments_count": 0
      }
    """
    And the uploaded file "resources/images/studio/1725019200-Cool-Studio-detail@2x.webp" exists
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I add the file "galaxy.jpg" from path "Studio" as "image_file"
    And the current time is "30.08.2025 13:00"
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "200"
    And I should get the json object:
    """
      {
        "id": "1",
        "name": "Cool Studio",
        "description": "cool description",
        "is_public": true,
        "enable_comments": true,
        "cover": {
          "thumb": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"},
          "card": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"},
          "detail": {"avif_1x": "REGEX_STRING_WILDCARD", "avif_2x": "REGEX_STRING_WILDCARD", "webp_1x": "REGEX_STRING_WILDCARD", "webp_2x": "REGEX_STRING_WILDCARD"}
        },
        "members_count": 2,
        "projects_count": 0,
        "activities_count": 2,
        "comments_count": 0
      }
    """
    And the uploaded file "resources/images/studio/1725019200-Cool-Studio-detail@2x.webp" does not exist
    And the uploaded file "resources/images/studio/1756558800-Cool-Studio-detail@2x.webp" exists

  Scenario: Only allow valid images as file upload
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value            |
      | name        | New Studio       |
      | description | with description |
    And I add the file "corrupt.jpg" from path "Studio" as "image_file"
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "image_file", "message": "Image file invalid"}
          ]
        }
      }
    """

  Scenario: Only allow supported image types as file upload
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value            |
      | name        | New Studio       |
      | description | with description |
    And I add the file "galaxy.tif" from path "Studio" as "image_file"
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "image_file", "message": "Image file type invalid"}
          ]
        }
      }
    """

  Scenario: Only allow supported image types as file upload
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have the POST parameters:
      | name        | value            |
      | name        | New Studio       |
      | description | with description |
    And I add the file "galaxy-too-large.jpg" from path "Studio" as "image_file"
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "image_file", "message": "Image file too large"}
          ]
        }
      }
    """

  Scenario: Updating a studio with valid fields and Accept-Language header set to German should return a German response
    Given I use a valid JWT Bearer token for "StudioAdmin"
    And I have a request header "CONTENT_TYPE" with value "multipart/form-data"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a request header "HTTP_ACCEPT_LANGUAGE" with value "de_DE"
    And I have the POST parameters:
      | name | value                                                                                                                                                                                 |
      | name | more than 180: ---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
    And I request "PATCH" "/api/studios/1"
    Then the response status code should be "422"
    And I should get the json object:
    """
      {
        "error": {
          "code": 422,
          "type": "validation_error",
          "message": "Validation failed",
          "details": [
            {"field": "name", "message": "Name zu lang"}
          ]
        }
      }
    """
