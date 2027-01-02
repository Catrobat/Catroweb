@web @project_page
Feature: Reactions to projects "likes"

  Background:
    Given there are users:
      | id | name       |
      | 1  | Catrobat   |
      | 2  | OtherUser  |
      | 3  | LovelyUser |

    And there are projects:
      | id | name     | description | owned by  | upload time      |
      | 1  | Minions  | p1          | Catrobat  | 01.01.2013 12:00 |
      | 2  | Minimies | p2          | Catrobat  | 01.01.2013 12:00 |
      | 3  | otherPro | p3          | OtherUser | 01.01.2013 12:00 |

    And there are project reactions:
      | project | user       | type      |
      | 2       | OtherUser  | smile     |
      | 2       | OtherUser  | thumbs_up |
      | 3       | Catrobat   | wow       |
      | 3       | LovelyUser | love      |
      | 3       | OtherUser  | love      |

  Scenario: Thumbs up button with on-click bubble should appear for projects without reactions
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    Then the element "#project-like-buttons-small" should be visible
    And I should see 1 "#project-like-buttons-small > *"
    And the element "#project-like-buttons-small > button[type='button'][aria-label]" should exist
    And the element "#project-like-detail-small > button[type='button'][data-like-type][aria-label]" should exist
    And the element "button#project-like-counter-small[type='button']" should exist
    And the element "#project-like-buttons-small .thumbs-up" should be visible
    And the element "#project-like-counter-small" should not be visible
    And the element "#project-like-detail-small" should not be visible
    When I click "#project-like-buttons-small .thumbs-up"
    And I wait for AJAX to finish
    Then the element "#project-like-detail-small" should be visible
    And I should see 4 "#project-like-detail-small > .btn"
    # bubble should disappear if I click anywhere
    And I click "body"
    And I wait for AJAX to finish
    Then the element "#project-like-detail-small" should not be visible

  Scenario: Thumbs up and smile button with on-click bubble and counter should appear for project 2
    Given I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "2"
    And the element "#project-like-buttons-small" should be visible
    And I should see 2 "#project-like-buttons-small > *"
    And the element "#project-like-buttons-small .thumbs-up" should be visible
    And the element "#project-like-buttons-small .smile" should be visible
    And the element "#project-like-counter-small" should be visible
    And the "#project-like-counter-small" element should contain "2"
    And the element "#project-like-detail-small" should not be visible
    When I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    Then the element "#project-like-detail-small" should be visible
    And I should see 4 "#project-like-detail-small > .btn"

  Scenario: Detail dialog for project 2 should open and show reactions
    Given I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "2"
    And the element "#project-like-modal" should not be visible
    And I click "#project-like-counter-small"
    And I wait for AJAX to finish
    Then the element "#project-like-modal" should be visible
    And I should see 3 "#project-like-modal .modal-body .nav-tabs .nav-item"
    And the "#all-tab > .reaction-count" element should contain "1"
    And the "#thumbs-up-tab > .reaction-count" element should contain "1"
    And the "#thumbs-up-tab > .visually-hidden" element should contain "Thumbs up"
    And the "#smile-tab > .reaction-count" element should contain "1"
    And the element "#love-tab" should not be visible
    And the element "#wow-tab" should not be visible
    And the element "#all-tab-content" should be visible
    And the element "#thumbs-up-tab-content" should not be visible
    And the element "#smile-tab-content" should not be visible
    And the element "#love-tab-content" should not be visible
    And the element "#wow-tab-content" should not be visible
    And I should see 1 "#all-tab-content .reaction"
    And the "#all-tab-content .reaction:first-child a" element should contain "OtherUser"
    And I should see 2 "#all-tab-content .reaction:first-child .types > i"
    And the element "#all-tab-content .reaction:first-child .types .smile" should be visible
    And the element "#all-tab-content .reaction:first-child .types .thumbs-up" should be visible
    When I click "#smile-tab"
    And I wait for AJAX to finish
    Then the element "#smile-tab-content" should be visible
    And the element "#all-tab-content" should not be visible
    And I should see 1 "#smile-tab-content .reaction"
    And the "#smile-tab-content .reaction:first-child a" element should contain "OtherUser"
    And I should see 2 "#smile-tab-content .reaction:first-child .types > i"
    And the element "#smile-tab-content .reaction:first-child .types .smile" should be visible
    And the element "#smile-tab-content .reaction:first-child .types .thumbs-up" should be visible
    And I click "#project-like-modal button.btn-close"
    And I wait for AJAX to finish
    Then the element "#project-like-modal" should not be visible

  Scenario: Detail dialog for project 3 should open and show reactions
    Given I am on "/app/project/3"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "3"
    And the element "#project-like-modal" should not be visible
    And I click ".like-counter"
    And I wait for AJAX to finish
    Then the element "#project-like-modal" should be visible
    And I should see 3 "#project-like-modal .modal-body .nav-tabs .nav-item"
    And the "#all-tab > .reaction-count" element should contain "3"
    And the "#love-tab > .reaction-count" element should contain "2"
    And the "#wow-tab > .reaction-count" element should contain "1"
    And the element "#thumbs-up-tab" should not be visible
    And the element "#smile-tab" should not be visible
    And the element "#all-tab-content" should be visible
    And the element "#thumbs-up-tab-content" should not be visible
    And the element "#smile-tab-content" should not be visible
    And the element "#love-tab-content" should not be visible
    And the element "#wow-tab-content" should not be visible
    And I should see 3 "#all-tab-content .reaction"
    And the "#all-tab-content .reaction:first-child a" element should contain "Catrobat"
    And I should see 1 "#all-tab-content .reaction:first-child .types > img"
    And the element "#all-tab-content .reaction:first-child .types .wow" should be visible
    And the "#all-tab-content .reaction:nth-child(3) a" element should contain "LovelyUser"
    And I should see 1 "#all-tab-content .reaction:nth-child(3) .types > i"
    And the element "#all-tab-content .reaction:nth-child(3) .types .love" should be visible
    When I click "#love-tab"
    And I wait for AJAX to finish
    Then the element "#love-tab-content" should be visible
    And the element "#all-tab-content" should not be visible
    And I should see 2 "#love-tab-content .reaction"
    And the "#love-tab-content" element should contain "OtherUser"
    And the "#love-tab-content" element should contain "LovelyUser"
    And the element "#love-tab-content .reaction:nth-child(1) .types .love" should be visible
    And the element "#love-tab-content .reaction:nth-child(2) .types .love" should be visible

  Scenario: A users reactions to a project should be marked
    Given I log in as "OtherUser"
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#project-like-counter-small" to contain "2"
    And I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    Then the element "#project-like-detail-small" should be visible
    And I should see 4 "#project-like-detail-small > .btn"
    And I should see 2 "#project-like-detail-small > .btn.active"
    And I should see 2 "#project-like-detail-small > .btn:not(.active)"
    And the element "#project-like-detail-small > .btn.active[data-like-type=1]" should exist
    And the element "#project-like-detail-small > .btn.active[data-like-type=2]" should exist
    And the element "#project-like-detail-small > .btn.active[data-like-type=3]" should not exist
    And the element "#project-like-detail-small > .btn.active[data-like-type=4]" should not exist

  Scenario: A logged-in user should be able to give several reactions to a single project and counter + icons should be refreshed
    Given I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    Then the element "#project-like-detail-small" should be visible
    When I click "#project-like-detail-small .btn[data-like-type=4]"
    And I wait for AJAX to finish
    And the "#project-like-counter-small" element should contain "1"
    And I should see 1 "#project-like-buttons-small > *"
    And the element "#project-like-buttons-small .wow" should be visible
    When I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    And I click "#project-like-detail-small .btn[data-like-type=2]"
    And I wait for AJAX to finish
    Then the "#project-like-counter-small" element should contain "2"
    And I should see 2 "#project-like-buttons-small > *"
    And the element "#project-like-buttons-small .smile" should be visible
    And the element "#project-like-buttons-small .wow" should be visible
    When I reload the page
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "2"
    And I should see 2 "#project-like-buttons-small > *"
    And the element "#project-like-buttons-small .smile" should be visible
    And the element "#project-like-buttons-small .wow" should be visible
    When I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    And I click "#project-like-detail-small .btn[data-like-type=1]"
    And I wait for AJAX to finish
    Then the "#project-like-counter-small" element should contain "3"
    And I should see 3 "#project-like-buttons-small > *"
    And the element "#project-like-buttons-small .thumbs-up" should be visible
    And the element "#project-like-buttons-small .smile" should be visible
    And the element "#project-like-buttons-small .wow" should be visible

  Scenario: Guests should be redirected to login page if they react to a project and the reaction should count after login
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    # click on Smile button
    And I click "#project-like-detail-small .btn:nth-child(2)"
    And I wait for AJAX to finish
    Then I should be on "/app/login"
    Then I fill in "OtherUser" for "_username"
    And I fill in "123456" for "_password"
    Then I press "Login"
    And I wait for AJAX to finish
    Then I should be logged in
    And the "#project-like-counter-small" element should contain "1"
    And the element "#project-like-buttons-small .smile" should be visible

  Scenario: A reaction a guest left behind is not sent when they come back to the project later
    Given I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    # click on Smile button
    And I click "#project-like-detail-small .btn:nth-child(2)"
    And I wait for AJAX to finish
    Then I should be on "/app/login"
    # The guest logs in later, not from the project, and first opens another project
    Given I log in as "OtherUser"
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "otherPro"
    When I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    Then the element "#project-like-counter-small" should not be visible
    And the element "#project-like-buttons-small .smile" should not exist

  Scenario: Many user reactions with correct reaction count
    Given there are 100 additional users
    And there are project reactions:
      | project | user    | type      |
      | 1       | User100 | thumbs_up |
      | 1       | User101 | thumbs_up |
      | 1       | User102 | thumbs_up |
      | 1       | User103 | thumbs_up |
      | 1       | User104 | thumbs_up |
      | 1       | User105 | thumbs_up |
      | 1       | User106 | thumbs_up |
      | 1       | User107 | thumbs_up |
      | 1       | User108 | thumbs_up |
      | 1       | User109 | thumbs_up |
      | 1       | User110 | thumbs_up |
      | 1       | User111 | thumbs_up |
      | 1       | User112 | thumbs_up |
      | 1       | User113 | thumbs_up |
      | 1       | User114 | thumbs_up |
      | 1       | User115 | thumbs_up |
      | 1       | User116 | thumbs_up |
      | 1       | User117 | thumbs_up |
      | 1       | User118 | thumbs_up |
      | 1       | User119 | thumbs_up |
      | 1       | User120 | thumbs_up |
      | 1       | User121 | thumbs_up |
      | 1       | User122 | thumbs_up |
      | 1       | User123 | thumbs_up |
      | 1       | User124 | thumbs_up |
      | 1       | User125 | thumbs_up |
      | 1       | User126 | thumbs_up |
      | 1       | User127 | thumbs_up |
      | 1       | User128 | thumbs_up |
      | 1       | User129 | thumbs_up |
      | 1       | User130 | thumbs_up |
      | 1       | User131 | thumbs_up |
      | 1       | User132 | thumbs_up |
      | 1       | User133 | thumbs_up |
      | 1       | User134 | thumbs_up |
      | 1       | User135 | thumbs_up |
      | 1       | User136 | thumbs_up |
      | 1       | User137 | thumbs_up |
      | 1       | User138 | thumbs_up |
      | 1       | User139 | thumbs_up |
      | 1       | User140 | thumbs_up |
      | 1       | User141 | thumbs_up |
      | 1       | User142 | thumbs_up |
      | 1       | User143 | thumbs_up |
      | 1       | User144 | thumbs_up |
      | 1       | User145 | thumbs_up |
      | 1       | User146 | thumbs_up |
      | 1       | User147 | thumbs_up |
      | 1       | User148 | thumbs_up |
      | 1       | User149 | thumbs_up |
      | 1       | User150 | thumbs_up |
      | 1       | User151 | thumbs_up |
      | 1       | User152 | thumbs_up |
      | 1       | User153 | thumbs_up |
      | 1       | User154 | thumbs_up |
      | 1       | User155 | thumbs_up |
      | 1       | User156 | thumbs_up |
      | 1       | User157 | thumbs_up |
      | 1       | User158 | thumbs_up |
      | 1       | User159 | thumbs_up |
      | 1       | User160 | thumbs_up |
      | 1       | User161 | thumbs_up |
      | 1       | User162 | thumbs_up |
      | 1       | User163 | thumbs_up |
      | 1       | User164 | thumbs_up |
      | 1       | User165 | thumbs_up |
      | 1       | User166 | thumbs_up |
      | 1       | User167 | thumbs_up |
      | 1       | User168 | thumbs_up |
      | 1       | User169 | thumbs_up |
      | 1       | User170 | thumbs_up |
      | 1       | User171 | thumbs_up |
      | 1       | User172 | thumbs_up |
      | 1       | User173 | thumbs_up |
      | 1       | User174 | thumbs_up |
      | 1       | User175 | thumbs_up |
      | 1       | User176 | thumbs_up |
      | 1       | User177 | thumbs_up |
      | 1       | User178 | thumbs_up |
      | 1       | User179 | thumbs_up |
      | 1       | User180 | thumbs_up |
      | 1       | User181 | thumbs_up |
      | 1       | User182 | thumbs_up |
      | 1       | User183 | thumbs_up |
      | 1       | User184 | thumbs_up |
      | 1       | User185 | thumbs_up |
      | 1       | User186 | thumbs_up |
      | 1       | User187 | thumbs_up |
      | 1       | User188 | thumbs_up |
      | 1       | User189 | thumbs_up |
      | 1       | User190 | thumbs_up |
      | 1       | User191 | thumbs_up |
      | 1       | User192 | thumbs_up |
      | 1       | User193 | thumbs_up |
      | 1       | User194 | thumbs_up |
      | 1       | User195 | thumbs_up |
      | 1       | User196 | thumbs_up |
      | 1       | User197 | thumbs_up |
      | 1       | User198 | thumbs_up |
      | 1       | User199 | thumbs_up |
    When I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "100"
    When I click "#project-like-counter-small"
    And I wait for AJAX to finish
    Then I should see 2 "#project-like-modal .modal-body .nav-tabs .nav-item"
    And the "#all-tab > .reaction-count" element should contain "100"
    And the "#thumbs-up-tab > .reaction-count" element should contain "100"
    And the "#smile-tab > .reaction-count" element should contain "0"
    And the element "#love-tab" should not be visible
    And the element "#wow-tab" should not be visible
    And the element "#all-tab-content" should be visible
    And the element "#thumbs-up-tab-content" should not be visible
    And I should see 100 "#all-tab-content .reaction"
    And I should see 1 "#all-tab-content .reaction:first-child .types > i"
    And the element "#all-tab-content .reaction:first-child .types .thumbs-up" should be visible
    When I click "#thumbs-up-tab"
    And I wait for AJAX to finish
    Then I should see 100 "#thumbs-up-tab-content .reaction"
    And the element "#project-reactions-show-more" should not be visible

  Scenario: More than 100 users who reacted are loaded with Show more, and each reaction type loads on its own tab
    Given there are 101 additional users
    And there are project reactions:
      | project | user     | type      |
      | 1       | User1000 | thumbs_up |
      | 1       | User1001 | thumbs_up |
      | 1       | User1002 | thumbs_up |
      | 1       | User1003 | thumbs_up |
      | 1       | User1004 | thumbs_up |
      | 1       | User1005 | thumbs_up |
      | 1       | User1006 | thumbs_up |
      | 1       | User1007 | thumbs_up |
      | 1       | User1008 | thumbs_up |
      | 1       | User1009 | thumbs_up |
      | 1       | User1010 | thumbs_up |
      | 1       | User1011 | thumbs_up |
      | 1       | User1012 | thumbs_up |
      | 1       | User1013 | thumbs_up |
      | 1       | User1014 | thumbs_up |
      | 1       | User1015 | thumbs_up |
      | 1       | User1016 | thumbs_up |
      | 1       | User1017 | thumbs_up |
      | 1       | User1018 | thumbs_up |
      | 1       | User1019 | thumbs_up |
      | 1       | User1020 | thumbs_up |
      | 1       | User1021 | thumbs_up |
      | 1       | User1022 | thumbs_up |
      | 1       | User1023 | thumbs_up |
      | 1       | User1024 | thumbs_up |
      | 1       | User1025 | thumbs_up |
      | 1       | User1026 | thumbs_up |
      | 1       | User1027 | thumbs_up |
      | 1       | User1028 | thumbs_up |
      | 1       | User1029 | thumbs_up |
      | 1       | User1030 | thumbs_up |
      | 1       | User1031 | thumbs_up |
      | 1       | User1032 | thumbs_up |
      | 1       | User1033 | thumbs_up |
      | 1       | User1034 | thumbs_up |
      | 1       | User1035 | thumbs_up |
      | 1       | User1036 | thumbs_up |
      | 1       | User1037 | thumbs_up |
      | 1       | User1038 | thumbs_up |
      | 1       | User1039 | thumbs_up |
      | 1       | User1040 | thumbs_up |
      | 1       | User1041 | thumbs_up |
      | 1       | User1042 | thumbs_up |
      | 1       | User1043 | thumbs_up |
      | 1       | User1044 | thumbs_up |
      | 1       | User1045 | thumbs_up |
      | 1       | User1046 | thumbs_up |
      | 1       | User1047 | thumbs_up |
      | 1       | User1048 | thumbs_up |
      | 1       | User1049 | thumbs_up |
      | 1       | User1050 | thumbs_up |
      | 1       | User1051 | thumbs_up |
      | 1       | User1052 | thumbs_up |
      | 1       | User1053 | thumbs_up |
      | 1       | User1054 | thumbs_up |
      | 1       | User1055 | thumbs_up |
      | 1       | User1056 | thumbs_up |
      | 1       | User1057 | thumbs_up |
      | 1       | User1058 | thumbs_up |
      | 1       | User1059 | thumbs_up |
      | 1       | User1060 | thumbs_up |
      | 1       | User1061 | thumbs_up |
      | 1       | User1062 | thumbs_up |
      | 1       | User1063 | thumbs_up |
      | 1       | User1064 | thumbs_up |
      | 1       | User1065 | thumbs_up |
      | 1       | User1066 | thumbs_up |
      | 1       | User1067 | thumbs_up |
      | 1       | User1068 | thumbs_up |
      | 1       | User1069 | thumbs_up |
      | 1       | User1070 | thumbs_up |
      | 1       | User1071 | thumbs_up |
      | 1       | User1072 | thumbs_up |
      | 1       | User1073 | thumbs_up |
      | 1       | User1074 | thumbs_up |
      | 1       | User1075 | thumbs_up |
      | 1       | User1076 | thumbs_up |
      | 1       | User1077 | thumbs_up |
      | 1       | User1078 | thumbs_up |
      | 1       | User1079 | thumbs_up |
      | 1       | User1080 | thumbs_up |
      | 1       | User1081 | thumbs_up |
      | 1       | User1082 | thumbs_up |
      | 1       | User1083 | thumbs_up |
      | 1       | User1084 | thumbs_up |
      | 1       | User1085 | thumbs_up |
      | 1       | User1086 | thumbs_up |
      | 1       | User1087 | thumbs_up |
      | 1       | User1088 | thumbs_up |
      | 1       | User1089 | thumbs_up |
      | 1       | User1090 | thumbs_up |
      | 1       | User1091 | thumbs_up |
      | 1       | User1092 | thumbs_up |
      | 1       | User1093 | thumbs_up |
      | 1       | User1094 | thumbs_up |
      | 1       | User1095 | thumbs_up |
      | 1       | User1096 | thumbs_up |
      | 1       | User1097 | thumbs_up |
      | 1       | User1098 | thumbs_up |
      | 1       | User1099 | thumbs_up |
      | 1       | User1100 | wow       |
    When I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "101"
    When I click "#project-like-counter-small"
    And I wait for AJAX to finish
    And I wait for the element "#all-tab-content .reaction" to be visible
    Then I should see 100 "#all-tab-content .reaction"
    And the element "#thumbs-up-tab" should be visible
    And I wait for the element "#wow-tab" to be visible
    And the element "#project-reactions-show-more" should be visible
    When I click "#project-reactions-show-more"
    And I wait for AJAX to finish
    And I wait for the element "#all-tab > .reaction-count" to contain "101"
    Then I should see 101 "#all-tab-content .reaction"
    And the element "#project-reactions-show-more" should not be visible
    When I click "#wow-tab"
    And I wait for AJAX to finish
    And I wait for the element "#wow-tab-content .reaction" to be visible
    Then I should see 1 "#wow-tab-content .reaction"
    And the "#wow-tab > .reaction-count" element should contain "1"
    And the element "#project-reactions-show-more" should not be visible

  Scenario: I should be able to give multiple reactions to a single project and the owner should be notified once
    Given I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    And I click "#project-like-detail-small .btn[data-like-type=1]"
    And I wait for AJAX to finish
    And I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    And I click "#project-like-detail-small .btn[data-like-type=2]"
    And I wait for AJAX to finish
    When I log in as "Catrobat"
    And I open the menu
    Then the element "#sidebar-notifications" should be visible
    When I am on "/app/notifications"
    And I wait for the page to be loaded
    And the element "#all-notif" should be visible
    And the element "#follow-notif" should be visible
    And the element "#reaction-notif" should be visible
    And the element "#comment-notif" should be visible
    And the element "#remix-notif" should be visible
    And the element ".notification-item" should be visible
    Then I should see text matching "OtherUser reacted to Minions."


  Scenario: I should be able to like multiple projects when I am logged in and it should notify the owner multiple times
    Given I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-detail-small .btn[data-like-type=1]"
    And I wait for AJAX to finish
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minimies"
    And I click "#project-like-detail-small .btn[data-like-type=4]"
    And I wait for AJAX to finish
    When I log in as "Catrobat"
    And I open the menu
    Then the element "#sidebar-notifications" should be visible
    When I am on "/app/notifications"
    And I wait for the page to be loaded
    And the element "#all-notif" should be visible
    And the element "#follow-notif" should be visible
    And the element "#reaction-notif" should be visible
    And the element "#comment-notif" should be visible
    And the element "#remix-notif" should be visible
    And the element ".notification-item" should be visible
    And I should see "OtherUser reacted to Minions."


  Scenario: The notification should disappear if I remove my reaction again
    Given I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-detail-small .btn[data-like-type=1]"
    And I wait for AJAX to finish
    When I log in as "Catrobat"
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    And the element ".notification-item" should be visible
    And I should see "OtherUser reacted to Minions."
    When I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-buttons-small"
    And I wait for AJAX to finish
    Then the element "#project-like-detail-small > .btn.active[data-like-type=1]" should exist
    When I click "#project-like-detail-small .btn[data-like-type=1]"
    And I wait for AJAX to finish
    Then the element "#project-like-detail-small > .btn:not(.active)[data-like-type=1]" should exist
    And the element "#project-like-counter-small" should not be visible
    And the "#project-like-counter-small" element should contain "0"
    When I log in as "Catrobat"
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    And the element ".notification-item" should not exist
    Then I should see text matching "It looks like you don't have any notifications."

  Scenario: I can't notify myself
    Given I log in as "OtherUser"
    And I am on "/app/project/1"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "Minions"
    And I click "#project-like-detail-small .btn[data-like-type=1]"
    And I wait for AJAX to finish
    And I am on "/app/project/3"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    And I wait for the element "#name" to contain "otherPro"
    And I click "#project-like-detail-small .btn[data-like-type=1]"
    And I wait for AJAX to finish
    And I am on "/app/notifications"
    And I wait for the page to be loaded
    Then the element ".notification-item" should not exist
    And I should not see "OtherUser reacted to otherPro."

  Scenario: Double-clicking the counter opens the dialog once and leaves the page usable
    Given I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "2"
    When I click "#project-like-counter-small" twice in a row
    And I wait for the element "#project-like-modal" to be visible
    Then I should see 1 ".modal-backdrop"
    When I click "#project-like-modal button.btn-close"
    And I wait for AJAX to finish
    Then the element "#project-like-modal" should not be visible
    And I wait for the element ".modal-backdrop" to appear and if so to disappear again
    And the element ".modal-backdrop" should not exist

  Scenario: A failed request hides the spinner with its class, so the next click can show it again
    Given the browser's requests to "*reactions/users*" fail
    And I am on "/app/project/2"
    And I wait for the page to be loaded
    And I wait for AJAX to finish
    Then I wait for the element "#project-like-counter-small" to contain "2"
    When I click "#project-like-counter-small"
    Then I wait for the element ".swal2-popup" to be visible
    And the element "#project-reactions-spinner-small" should not be visible
    And the element "#project-reactions-spinner-small.d-none" should exist
    And the element "#project-reactions-spinner-small[style]" should not exist
