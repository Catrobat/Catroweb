@web @follow
Feature: Load more users on the followers page

  Scenario Outline: Load more users from the next page
    Given 22 users follow:
      | id | name   |
      | 1  | Player |
    And there are followers:
      | name   | following                                                                                                                                     |
      | Player | User2, User3, User4, User5, User6, User7, User8, User9, User10, User11, User12, User13, User14, User15, User16, User17, User18, User19, User20, User21, User22 |
    And I log in as "Player"
    And I should be logged in
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And the element "#<tab>" should be visible
    When I click "#<tab>"
    Then the element "#<list>-load-more" should be visible
    And I wait for the element "#<list>-count" to contain "21"
    And the element "#<cards>-cards" should not contain "User9"
    When I click "#<list>-load-more"
    Then I wait for the element "#<cards>-cards" to contain "User9"
    And the "#<cards>-cards" element should contain "User10"
    And the element "#<list>-load-more" should not be visible

    Examples:
      | tab          | list      | cards     |
      | follower-tab | followers | follower  |
      | follows-tab  | following | following |

  Scenario: Following someone keeps the users added by "Load more"
    Given 22 users follow:
      | id | name   |
      | 1  | Player |
    And I log in as "Player"
    And I should be logged in
    And I am on "/app/follower"
    And I wait for the page to be loaded
    And the element "#follower-tab" should be visible
    When I click "#follower-tab"
    And I wait for the element "#followers-count" to contain "21"
    And I click "#followers-load-more"
    And I wait for the element "#follower-cards" to contain "User9"
    And I click "#follower-cards .follow-btn"
    Then I wait for the element "#following-count" to contain "1"
    And the "#follower-cards" element should contain "User9"
    And the element "#followers-load-more" should not be visible
