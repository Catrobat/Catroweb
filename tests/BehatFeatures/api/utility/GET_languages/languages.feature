@api
Feature: GET /api/languages returns available languages localized by Accept-Language

  Scenario: Default language names should be in English
    Given I request "GET" "/api/languages"
    Then the response status code should be "200"
    Then the response should have language list structure
    Then the response should contain the following languages:
      | Language Code | Display Name            |
      | en-US         | English (United States) |
      | fr-FR         | French (France)         |

  Scenario: When Accept-Language is French, language names should be in French
    Given I have a request header "HTTP_ACCEPT_LANGUAGE" with value "fr"
    And I request "GET" "/api/languages"
    Then the response status code should be "200"
    Then the response should have language list structure
    Then the response should contain the following languages:
      | Language Code | Display Name         |
      | en-US         | anglais (États-Unis) |
      | fr-FR         | français (France)    |

  Scenario: When Accept-Language is German, language names should be in German
    Given I have a request header "HTTP_ACCEPT_LANGUAGE" with value "de"
    And I request "GET" "/api/languages"
    Then the response status code should be "200"
    Then the response should have language list structure
    Then the response should contain the following languages:
      | Language Code | Display Name                  |
      | en-US         | Englisch (Vereinigte Staaten) |
      | fr-FR         | Französisch (Frankreich)      |

  Scenario: A browser's Accept-Language list starting with a language without region should be used
    Given I have a request header "HTTP_ACCEPT_LANGUAGE" with value "fr,fr-FR;q=0.8,en-US;q=0.5,en;q=0.3"
    And I request "GET" "/api/languages"
    Then the response status code should be "200"
    Then the response should contain the following languages:
      | Language Code | Display Name      |
      | fr-FR         | français (France) |

  Scenario: The weights of Accept-Language should decide, not the order
    Given I have a request header "HTTP_ACCEPT_LANGUAGE" with value "en;q=0.5,de;q=0.9"
    And I request "GET" "/api/languages"
    Then the response status code should be "200"
    Then the response should contain the following languages:
      | Language Code | Display Name             |
      | fr-FR         | Französisch (Frankreich) |

  Scenario: The script of the preferred language should be used
    Given I have a request header "HTTP_ACCEPT_LANGUAGE" with value "sr_Latn"
    And I request "GET" "/api/languages"
    Then the response status code should be "200"
    Then the response should contain the following languages:
      | Language Code | Display Name          |
      | fr-FR         | francuski (Francuska) |

  Scenario: Cached language names vary by Accept-Language
    Given I have a request header "HTTP_ACCEPT_LANGUAGE" with value "fr"
    And I request "GET" "/api/languages"
    Then the response status code should be "200"
    And the response Header should contain the key "ETAG"
    And the response Header should contain the key "Vary" with the value 'Accept-Language'
