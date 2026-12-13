@api @user
Feature: Search users

  To find users, users should be able to search all available users for specific words

  Background:
    Given there are users:
      | name         | password | id | consent_status |
      | Catrobat     | 12345    | 1  | not_required   |
      | User1        | vwxyz    | 2  | not_required   |
      | NewUser      | 54321    | 3  | not_required   |
      | Catroweb     | 54321    | 4  | not_required   |
      | пользователь | 54321    | 5  | not_required   |
      | CatroKid     | 54321    | 6  | pending        |
      | CatroGone    | 54321    | 7  | revoked        |
    And there are followers:
      | name     | following       |
      | Catrobat | User1, Catroweb |
      | NewUser  | Catrobat        |
      | Catroweb | User1, NewUser  |
    And there are projects:
      | id        | name     | owned by | version | private | visible |
      | isxs-adkt | Webteam  | Catroweb | 0.8.5   | false   | true    |
      | tvut-irkw | Catroweb | NewUser  | 0.8.5   | false   | true    |
    And I wait for the search index to be updated

  Scenario: Search for users with specific word in username

    Given I have a parameter "query" with value "Catro"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/users/search"
    Then the response status code should be "200"
    Then the response should have the default users model structure
    Then the response should contain users in the following order:
      | Name     |
      | Catrobat |
      | Catroweb |

  Scenario: Search for users with specific word in username

    Given I have a parameter "query" with value "NewUser"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/users/search"
    Then the response status code should be "200"
    Then the response should have the default users model structure
    Then the response should contain users in the following order:
      | Name    |
      | NewUser |

  Scenario: Search for users with specific word in username

    Given I have a parameter "query" with value "п"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/users/search"
    Then the response status code should be "200"
    Then the response should have the default users model structure
    Then the response should contain users in the following order:
      | Name         |
      | пользователь |

  Scenario: Search for users with specific word in id

    Given I have a parameter "query" with value "2"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/users/search"
    Then the response status code should be "200"
    Then the response should have the default users model structure
    Then the response should contain users in the following order:
      | Name  |
      | User1 |

  Scenario: Search for users with specific word should only return users

    Given I have a parameter "query" with value "Catroweb"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/users/search"
    Then the response status code should be "200"
    Then the response should have the default users model structure
    Then the response should contain users in the following order:
      | Name     |
      | Catroweb |

  Scenario: Search for users with specific word should only return users; specified attributes

    Given I have a parameter "query" with value "Catroweb"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a parameter "attributes" with value "id,username,following"
    And I request "GET" "/api/users/search"
    Then the response status code should be "200"
    And I should get the json object:
    """
    {
      "data": [
        {
          "id": "4",
          "username": "Catroweb",
          "following": 2
        }
      ],
      "has_more": false
    }
    """

  Scenario: A cursor beyond Elasticsearch's result window returns an empty page instead of an error

    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/users/search?query=Catro&cursor=MTAwMDA%3D"
    Then the response status code should be "200"
    Then I should get the json object:
      """
      {
        "data": [],

        "has_more": false
      }
      """

  Scenario: A query with more than 20 words is rejected

    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/users/search?query=a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a"
    Then the response status code should be "400"
    And the client response should contain "invalid_query"
