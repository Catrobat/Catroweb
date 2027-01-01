@api
Feature: Comment translation should be cached

  Background:
    Given there are users:
      | id | name     |
      | 1  | Catrobat |
    And there are projects:
      | id | name     | owned by | description   | credit   |
      | 1  | project1 | Catrobat | mydescription | mycredit |
    And there are comments:
      | id                                   | project_id | user_id | text |
      | 00000000-0000-0000-0000-000000000001 | 1          | 1       | c1   |
    And I use a valid JWT Bearer token for "Catrobat"

  Scenario: Comment translation should include etag
    Given I request "GET" "/api/comments/00000000-0000-0000-0000-000000000001/translation?target_language=fr"
    Then the response status code should be "200"
    And the response Header should contain the key "ETAG" with the value '"a9f7e97965d6cf799a529102a973b8b9autofr"'

  Scenario: Comment translation should be cached when comment is not modified
    Given I have a request header "HTTP_IF_NONE_MATCH" with value '"a9f7e97965d6cf799a529102a973b8b9autofr"'
    And I request "GET" "/api/comments/00000000-0000-0000-0000-000000000001/translation?target_language=fr"
    Then the response status code should be "304"

  Scenario: Comment translation should be cached when the web server made the etag weak
    Given I have a request header "HTTP_IF_NONE_MATCH" with value 'W/"a9f7e97965d6cf799a529102a973b8b9autofr"'
    And I request "GET" "/api/comments/00000000-0000-0000-0000-000000000001/translation?target_language=fr"
    Then the response status code should be "304"

  Scenario: Comment translation should not be cached when comment is changed
    Given I have a request header "HTTP_IF_NONE_MATCH" with value '"different value"'
    And I request "GET" "/api/comments/00000000-0000-0000-0000-000000000001/translation?target_language=fr"
    Then the response status code should be "200"

  Scenario: Comment translation should not be cached when target language changes
    Given I have a request header "HTTP_IF_NONE_MATCH" with value '"a9f7e97965d6cf799a529102a973b8b9autofr"'
    And I request "GET" "/api/comments/00000000-0000-0000-0000-000000000001/translation?target_language=es"
    Then the response status code should be "200"
    And the response Header should contain the key "ETAG" with the value '"a9f7e97965d6cf799a529102a973b8b9autoes"'

  Scenario: Comment translation should not be cached when the source language changes
    Given I have a request header "HTTP_IF_NONE_MATCH" with value '"a9f7e97965d6cf799a529102a973b8b9autofr"'
    And I request "GET" "/api/comments/00000000-0000-0000-0000-000000000001/translation?target_language=fr&source_language=de"
    Then the response status code should be "200"
    And the response Header should contain the key "ETAG" with the value '"a9f7e97965d6cf799a529102a973b8b9defr"'

  Scenario: A language the translator has no model for returns 422
    Given I request "GET" "/api/comments/00000000-0000-0000-0000-000000000001/translation?target_language=fr&source_language=ru"
    Then the response status code should be "422"
