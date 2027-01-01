@api @projects
Feature: Search projects

  To find programs, users should be able to search all available programs for specific words

  Background:
    Given there are users:
      | name     | password | id |
      | Catrobat | 12345    | 1  |
      | User1    | vwxyz    | 2  |
      | NewUser  | 54321    | 3  |
    And there are extensions:
      | id | internal_title |
      | 1  | arduino        |
      | 2  | drone          |
      | 3  | mindstorms     |
      | 4  | phiro          |
      | 5  | raspberry_pi   |
    And there are projects:
      | id        | name            | description               | owned by | extensions       | upload time      | version | language version | private | visible |
      | qysm-rhwt | Galaxy War      | description1              | User1    | arduino          | 01.01.2014 12:00 | 0.8.5   | 0.982            | false   | true    |
      | phci-etqx | Minions         |                           | Catrobat | drone            | 02.02.2014 14:00 | 0.8.5   | 0.985            | false   | true    |
      | bbns-hixd | Fisch           |                           | User1    | mindstorms       | 10.01.2012 14:00 | 0.8.5   | 0.985            | true    | true    |
      | rppk-kkri | Ponny           | description2              | User1    | phiro            | 09.01.2012 14:00 | 0.8.5   | 0.985            | false   | false   |
      | nhre-xzvg | MarkoTheBest    |                           | NewUser  | raspberry_pi     | 08.01.2012 14:00 | 0.8.5   | 0.985            | false   | true    |
      | ydmf-tbms | Whack the Marko | p                         | Catrobat | drone,mindstorms | 01.02.2012 14:00 | 0.8.5   | 0.985            | false   | true    |
      | anxu-nsss | Superponny      | description1 description2 | User1    | mindstorms       | 06.01.2012 14:00 | 0.8.5   | 0.985            | false   | true    |
      | kbrw-khwf | ponny           |                           | NewUser  | arduino          | 05.01.2012 14:00 | 0.8.5   | 0.985            | false   | true    |
      | isxs-adkt | Webteam         |                           | NewUser  | arduino          | 04.01.2012 14:00 | 0.8.5   | 0.984            | false   | true    |
      | tvut-irkw | Fritz the Cat   |                           | NewUser  | mindstorms       | 03.01.2012 14:00 | 0.8.5   | 0.985            | false   | true    |
    And I wait for the search index to be updated

  Scenario: Search for projects with specific word

    Given I have a parameter "query" with value "Galaxy"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then the response should contain projects in the following order:
      | Name       |
      | Galaxy War |

  Scenario: Private projects must not appear in the results

    Given I have a parameter "query" with value "Fisch"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then I should get the json object:
      """
      {
        "data": [],

        "has_more": false
      }
      """

  Scenario: Hidden projects must not appear in the results

    Given I have a parameter "query" with value "Ponny description2"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then I should get the json object:
      """
      {
        "data": [],

        "has_more": false
      }
      """

  Scenario: Search for projects with specific word

    Given I have a parameter "query" with value "Galaxy"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then the response should contain projects in the following order:
      | Name       |
      | Galaxy War |

  Scenario: Search for project with description query

    Given I have a parameter "query" with value "description"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    Then the response should contain projects in the following order:
      | Name       |
      | Galaxy War |
      | Superponny |


  Scenario: Search for project with specific extension

    Given I have a parameter "query" with value "arduino"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then the response should contain projects in the following order:
      | Name       |
      | ponny      |
      | Galaxy War |
      | Webteam    |

  Scenario: Cursor pagination - search page 1 then page 2 via cursor

    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search/?query=arduino&limit=2"
    Then the response status code should be "200"
    Then the response should contain projects in the following order:
      | Name       |
      | ponny      |
      | Galaxy War |
    And the client response should contain "has_more"
    And I save the next_cursor from the response
    When I request page 2 with the saved cursor at "/api/projects/search/?query=arduino&limit=2"
    Then the response status code should be "200"
    Then the response should contain projects in the following order:
      | Name    |
      | Webteam |

  Scenario: Search for project with specific extension with max_version = 0.984
    Given I have a parameter "query" with value "arduino"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search/?max_version=0.984"
    Then the response status code should be "200"
    Then the response should have the default projects model structure
    Then the response should contain projects in the following order:
      | Name       |
      | Galaxy War |
      | Webteam    |

  Scenario: Search for project with specific extension with max_version = 0.984 and with specified attributes
    Given I have a parameter "query" with value "arduino"
    And I have a request header "HTTP_ACCEPT" with value "application/json"
    And I have a parameter "max_version" with value "0.984"
    And I have a parameter "attributes" with value "id,name,description,author"
    And I request "GET" "/api/projects/search/"
    Then the response status code should be "200"
    And I should get the json object:
      """
      {
        "data": [
          {
            "id": "qysm-rhwt",
            "name": "Galaxy War",
            "author": "User1",
            "description": "description1"
          },
          {
            "id": "isxs-adkt",
            "name": "Webteam",
            "author": "NewUser",
            "description": ""
          }
        ],

        "has_more": false
      }
      """


  Scenario: A cursor beyond Elasticsearch's result window returns an empty page instead of an error

    Given I have a request header "HTTP_ACCEPT" with value "application/json"
    And I request "GET" "/api/projects/search/?query=arduino&cursor=MTAwMDA%3D"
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
    And I request "GET" "/api/projects/search?query=a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a+a"
    Then the response status code should be "400"
    And the client response should contain "invalid_query"
