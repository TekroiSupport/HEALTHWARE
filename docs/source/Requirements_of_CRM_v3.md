**CRM Workflow**

The sales process covers the complete journey, including Lead
Generation, Prospecting, Sales Stages, and Order Management, Customer
profiling

Leads are generated through multiple channels, including conferences,
workshops, referrals, marketing activities, and proactive follow-ups by
the sales team

As part of the standard sales process, all customer interactions and
calls must be recorded in the CRM, regardless of whether the interaction
is a cold call, an initial enquiry, or an active sales opportunity. This
ensures complete visibility of customer interactions, enables effective
follow-up, and maintains an accurate record of the sales pipeline.

### **Cluster Segregation**

Every BP (Customer/Lead) has to be mapped to region in addition to the
Cluster, means that each customer or lead must be assigned to both a
Cluster and a Region in the CRM.

### **Cold Calling Process**

During a cold call, the Sales Employee approaches a Lead to introduce
and explain the relevant products and understand the Lead’s
requirements. Based on the interaction, the Sales Employee should
qualify the Lead and determine whether it is a potential Opportunity or
should remain a Cold Call.

### **Cold-Call Workflow**

**Step 1: Lead Identification**

- Lead is received through available channels such as conferences,
  workshops, references, website enquiries, or sales follow-up.

- Lead is assigned to the respective Sales Employee.

- Basic Lead information is captured in the CRM.

**Step 2: Initial Call**

- Sales Employee contacts the Lead and introduces the company and
  relevant products.

- The employee records the activity in the CRM.

- The system should capture the date, time, contact person,
  communication type, and outcome.

**Step 3: Lead Profiling**

The Sales Employee need to capture the key information required to
understand and qualify the Lead:

- Entity/Organization Name

- Contact Person and Contact Details

- Specialty/Department

- Product/Category of Interest

- Lead Source

- Location

- Basic Customer Profile (*Need to discuss with Dr Ramana*)

- Current Requirement, if any...

**Step 4: Lead Qualification**

Based on the interaction, the Sales Employee determines whether the Lead
has a genuine business requirement.

The Lead can be classified as:

- Qualified / Opportunity – Lead has a relevant requirement and
  potential business opportunity.

- Cold Call – Lead does not currently qualify as an Opportunity.

**Step 5a: If Qualified – Convert to Opportunity**

If the Lead is qualified:

- Update the Lead status to Qualified.

- Convert the Lead into an Opportunity.

- Capture the relevant product, estimated requirement, expected
  timeline, and other opportunity details.

- Move the Opportunity through the defined sales stages.

- Schedule the next follow-up activity.

**Step 5b: If Not Qualified – Mark as Cold Call**

If the Lead is not qualified:

- Mark the Lead as Cold Call.

- Select the appropriate Reason for Cold Call from a predefined
  dropdown.

- Record any important remarks or observations.

- Schedule a future follow-up if required.

**Step 6: Follow-Up / Re-engagement**

For Leads that may become relevant in the future:

- Set a follow-up date.

- Record the follow-up activity in the CRM.

- Reassess the Lead when the next interaction takes place.

- If the Lead develops a genuine requirement, it can be re-qualified and
  converted into an Opportunity.

**Step 7: Closure & Reporting**

If no further action is required, the Lead can be closed with an
appropriate closure reason. All activities and outcomes should remain
available for reporting and future reference.

### **Data-Capture** 

To ensure consistent and reliable data, the system should use predefined
dropdowns, picklists, radio buttons, and checkboxes wherever possible,
with minimal free-text fields.

Recommended standardized fields include:

- Lead Source

- Product/Category

- Specialty

- Lead Status

- Qualification Status

- Cold-Call Reason

- Call Outcome

- Next Action

- Follow-Up Date

- Opportunity Status

Free-text should be limited to Remarks/Additional Information where
specific details cannot be captured through predefined options.

### **Simplified Workflow**

Lead Received → Lead Assigned → Cold Call → Lead Profiling →
Qualification

Qualified → Opportunity → Sales Stages → Order

Not Qualified → Cold Call → Reason Captured → Follow-Up / Close

This workflow will provide a structured process for the sales team while
ensuring that all Lead and Cold-Call activities are consistently
recorded in the CRM.

<span class="mark">Should have provisions to filter total Leads, and
total leads form each source, total Opportunities and which leads
source, total orders won and lost, to Calculate Lead to Opportunities
conversion Percentage and Opportunity to Order Conversion
Percentage</span>, <span class="mark">Reason for Lost</span>
<span class="mark">Separate filter to track total no of leads from each
source at all stages</span>

**Opportunity:**

When a Lead is successfully qualified and identified as having a genuine
business requirement, the Lead should be converted into an Opportunity
in the CRM. The Opportunity should then be tracked through predefined
sales stages until it is either converted into an Order or closed as
Lost/Cancelled.

<table>
<colgroup>
<col style="width: 9%" />
<col style="width: 25%" />
<col style="width: 65%" />
</colgroup>
<thead>
<tr class="header">
<th><strong>Code</strong></th>
<th><strong>Opportunity Stage</strong></th>
<th><strong>What happens at this stage</strong></th>
</tr>
</thead>
<tbody>
<tr class="odd">
<td><strong>A</strong></td>
<td><strong>Prospect /</strong><br />
<strong>Early Stage</strong></td>
<td>Qualified opportunity, requirement is identified and being
explored.</td>
</tr>
<tr class="even">
<td><strong>B</strong></td>
<td><strong>Demo</strong></td>
<td>Customer may request for a demo, First or subsequent demos can be
recorded here.</td>
</tr>
<tr class="odd">
<td><strong>C</strong></td>
<td><strong>Quotation / Budget Evaluation</strong></td>
<td>Quotation can be created at this stage, Multiple quotation revisions
can be managed under the same Opportunity.</td>
</tr>
<tr class="even">
<td><strong>D</strong></td>
<td><strong>Negotiation</strong></td>
<td>Technical and budget evaluation is completed and the requirement has
moved to procurement.</td>
</tr>
<tr class="odd">
<td><strong>E</strong></td>
<td><strong>Cancelled / Discontinued / Lost</strong></td>
<td>Opportunity is no longer active. A mandatory reason should be
selected.</td>
</tr>
<tr class="even">
<td><strong>F</strong></td>
<td><strong>Order</strong></td>
<td>Customer order has been received</td>
</tr>
</tbody>
</table>

## **Quotation, Discount & Order Management**

### **1. Quotation Creation**

Sales Representatives should be able to create quotations directly from
the Opportunity. Each quotation must remain linked to the relevant
Opportunity, Principal, Customer/Dealer, Items, and BOM.

Multiple quotation iterations may be required during the sales cycle due
to changes in quantity, pricing, configuration, discount, or customer
requirements.

Each quotation iteration should therefore be maintained as a separate
quotation/version under the same Opportunity, while retaining the
complete history of previous quotations.

The CRM should clearly identify the latest/current quotation for the
Opportunity.  
  
Quote can be in a various categories like, Budgetry Quote, Discounted
Quote1, Discounted Quote2…Proforma Invoice, then Order.

### **2. Principal-wise Discount Structure**

All discounts provided by Sales Representatives must follow the
Principal-specific discount policy configured in the CRM.

The system should support different discount limits and approval
hierarchies for each Principal.

#### **Example – Richard Wolf**

| **Discount Level**          | **Approval Requirement**             |
|-----------------------------|--------------------------------------|
| **Up to 15%**               | Sales Exec.can apply the discount    |
| **Above 15% and up to 30%** | Approval required from Sales Manager |
| **Above 30%**               | Approval required from Sales Support |

The system should automatically identify the applicable approval level
based on the discount entered.

### **3. Row-wise Discount**

Discounts must be applied at individual quotation-line level rather than
only at the overall quotation level.

For each quotation line, the system should display:

- Item/Product

- Part Number

- Quantity

- List Price

- Discount %

- Discount Amount

- Net Selling Price

- MSP (Minimum Selling Price)only MRP should be visible in the print
  Layout and MSP should be displayed only on the screen as per their
  eligibility

- Approval Status, where applicable

### **4. MSP – Minimum Selling Price**

The **MSP (Minimum Selling Price)** should be maintained against each
applicable product and displayed to the Sales Exec.in the quotation
screen.

MSP should be:

- Automatically retrieved from the Item Master

- Displayed in read-only mode

- Visible for each quotation line

- Not editable by Sales Representatives

The Sales Exec.can enter the proposed selling price/discount, but cannot
modify the system-defined MSP.

### **MSP Exception Approval**

If the proposed selling price results in a discount or selling price
that falls below the defined MSP, the quotation should automatically
trigger a special MSP approval workflow.

The quotation should not be finalized or submitted to the customer until
the required approval is obtained.

The system should record:

- MSP

- Proposed Selling Price

- Variance from MSP

- Reason for exception

- Approver remarks

- Approval date/time

- Approval status

### **MSP Deviation**

At the time of approval RM should be able to see the MSP of the product
and RM should take a decision whether to approve or not, if it still
requires additional discount then RM has to send for an approval for
National Sales Manager(NSM) where NSM should be able to see the GM for
approving the quotation.

#### **Mobile Approval**

Approvers should be able to review and approve/reject quotations from
their mobile devices.

The approval request should provide sufficient context, including:

- Customer/Dealer

- Opportunity

- Principal

- Items

- Quantity

- List Price

- Discount

- MSP

- Proposed Selling Price

- Total Deal Value

- Margin/Commercial impact, where applicable

- Reason for exception

- Previous quotation/revision, where relevant

The approver should be able to Approve, Reject, or Send Back for
Revision without needing to access the full CRM desktop application.
<span class="mark">Notification to the requested person once its
approved</span>

### **6. Predictive / Related Item Selection**

When a Sales Exec.selects an item, the CRM should automatically display
related or compatible items from the Item Master for selection.

For example: If the Selected Item: Logic 4K

The system should display the relevant products/accessories/consumables
associated with Logic 4K, allowing the Sales Exec.to select the required
items without manually searching through the complete Item Master.

This should be based on predefined Item Relationships / Compatible Items
maintained in the Item Master.

## **7. Dealer Sales & End-User Tracking**

The CRM should support Dealer Sales separately from direct End-User
Sales.

In a Dealer transaction:

Principal → Healthware → Dealer → End User

The Dealer places the Order with Healthware, but the actual products may
ultimately be supplied to an End User.

The system should therefore capture both:

- Dealer details

- End-User details

The Dealer Order should be linked to the relevant End-User PO wherever
available.

### **Example**

A Dealer places an Order with Healthware for 10 Nos.

The Dealer provides an End-User PO for 5 Nos.

The CRM should allow the system to record and link:

- Dealer PO details

- End-User PO details

- Dealer PO quantity – 10 Nos.

- End-User PO quantity – 5 Nos.

- Dealer Selling Price

- End-User Selling Price

- Item/Part Number

- Serial Numbers supplied

- Supply/Delivery details

- Installation details

- Installation Report

- Related Quotation

- Related Opportunity

The system should support situations where a single Dealer Order is
fulfilled against multiple End-User POs, and where an End-User PO is
fulfilled through one or more Dealer Orders, subject to the applicable
business process.

## **8. Serial Number Traceability**

For products requiring serial-number tracking, the serial numbers
supplied by Healthware should be captured against the relevant
Order/Delivery.

The system should maintain the relationship:

Opportunity → Quotation → Dealer PO → End-User PO → Order → Delivery →
Serial Number → Installation

This will allow users to trace exactly which End-User PO and Dealer
transaction a particular serial-numbered product was supplied against.

## **9. Installation Report Tracking**

Where the Dealer subsequently provides an Installation Report, the
report should be uploaded/recorded against the relevant transaction.

The CRM should allow users to search by:

- Dealer

- End User

- Dealer PO

- End-User PO

- Order

- Item/Part Number

- Serial Number

- Installation Report

The system should then display the complete supply history, including
the applicable Dealer Selling Price and End-User Selling Price.

**<span class="mark">Robotic Opportunity report should have following
fields</span>**

- <span class="mark">Product / System</span>

- <span class="mark">Name of Account</span>

- <span class="mark">Name of HCP</span>

- <span class="mark">Country</span>

- <span class="mark">City</span>

- <span class="mark">Hotspot</span>

- <span class="mark">City Type: T1-Tier 1, T2,T3</span>

- <span class="mark">Region</span>

- <span class="mark">Leader</span>

- <span class="mark">Competition: Medbot, DV,CMR,SSI,Edge,Kangduo</span>

- <span class="mark">Account type</span>

- <span class="mark">DoI Curve</span>

- <span class="mark">Risk Appetite (Low/Medium/High)</span>

- <span class="mark">Financial Capability (Low/Medium/High)</span>

- <span class="mark">Current Stage</span>

  - <span class="mark">C1 Lead (Approach don't know if they are looking
    to buy)</span>

  - <span class="mark">C2 Prospect (Discussion/PPt with Surgeons/ end
    user)</span>

  - <span class="mark">C3 "Demo , if needed, or case videos/ visitation
    to Indian CoE</span>

  - <span class="mark">mentally convinced"</span>

  - <span class="mark">C4 Level 1 : Stakeholder negotitaions- Surgeon,
    Purchase, Finance</span>

  - <span class="mark">C5 Close with 10% payment,PO</span>

<!-- -->

- <span class="mark">Remarks</span>

- <span class="mark">Prob</span>

- <span class="mark">Month of purchase 2025, 2026</span>

- <span class="mark">User</span>

- <span class="mark">Influencer</span>

- <span class="mark">Gatekeeper</span>

- <span class="mark">Decision Maker</span>

- <span class="mark">Remarks</span>

## **10. Item-Level Forecasting from the Latest Quotation**

The Opportunity should support item-level forecasting based on the
latest quotation.

For each item in the latest quotation, the Sales Exec.should be able to
indicate the item's expected status for forecasting purposes.

For example:

- Expected to Order

- Likely to Order

- Not Expected

- Deferred

- Cancelled

The system should allow the Sales Exec.to mark the applicable forecast
status for each item, rather than applying a single forecast status to
the entire Opportunity.

This is important where an Opportunity contains multiple products and
only some of the quoted items are expected to be ordered.

### **Principal Order Forecast**

The item-level forecast should feed into the Principal Order Forecast,
allowing Healthware to estimate the products and quantities that are
likely to be ordered and plan the corresponding purchase/order
requirements with the Principal.

The forecast should consider:

- Opportunity

- Latest quotation

- Item/Part Number

- Forecast quantity

- Expected order date

- Forecast status

- Principal

- Customer/Dealer

- Probability/Level of Interest

### **Overall Process**

**Opportunity**

↓

**Create Quotation**

↓

**Select Items / Predictive Related Items**

↓

**Apply Row-wise Discounts**

↓

**Check MSP**

↓

**Discount /MSP Approval, if required**

↓

**Quotation Revision, if required**

↓

**Latest Quotation**

↓

**Item-level Order Forecast**

↓

**Principal Order Forecast**

↓

**Dealer PO / End-User PO**

↓

**Order & Serial Number Tracking**

↓

**Installation Report & Supply Traceability**

## **Activities**

The CRM should provide a calendar-based activity management system to
plan, schedule, and track all sales and customer-facing activities.

Sales Representatives should be able to create and manage:

- Appointments

- Customer calls

- Meetings

- Follow-ups

- Product demonstrations with <span class="mark">Feedback forms</span>

- Site visits

- Other customer-related activities

Each activity should be linked to the relevant Lead, Opportunity,
Hospital/Account, Contact, or Doctor, wherever applicable.

The system should provide:

- Calendar and list views

- Activity reminders

- Follow-up dates and due dates

- Activity status such as Planned, Completed, Rescheduled, or Cancelled

- Activity history

- Next-action tracking <span class="mark">Popup Reminders</span>

### **Notifications & Reminders**

The CRM should provide automated reminders through available
communication channels such as:

- Email

- WhatsApp

- CRM/mobile notifications

For customer follow-ups, the system should be able to generate a draft
reminder or follow-up message for Sales Exec.review and approval before
sending.

# **Marketing Activities & Lead Distribution**

Leads generated through Conferences, Workshops, Exhibitions, Campaigns,
and other marketing activities should be captured in the CRM against the
specific event/campaign.

### **Event-wise Lead Capture**

For every marketing event, the CRM should maintain:

- Event/Conference/Workshop Name

- Event Date

- Location

- Organizer, where applicable

- Leads generated

- Lead source

- Product/Specialty of interest

- Lead contact details

- Assigned region <span class="mark">Notification to assigned
  person</span>

- Lead status

- Follow-up status

This will allow to evaluate the effectiveness of individual conferences
and workshops based on the number and quality of Leads generated and
subsequent Opportunities/Orders. <span class="mark">Tracking for Lead to
Order from each Event</span>

### **Region-wise Lead Allocation**

Leads should be automatically or manually allocated based on the defined
geographical region.

The workflow should be:

Marketing Event → Leads Captured → Region Identified → Regional Manager
→ Sales Representative

The Regional Manager should be responsible for assigning the Leads to
appropriate team members.

The system should maintain the complete assignment history, including:

- Date of assignment

- Regional Manager

- Sales Representative

- Reassignment history

- Current Lead owner

# **Account Profiling**

The CRM should maintain a comprehensive Account Profile that provides
Sales, Marketing, Service, and Management teams with a single source of
information about the customer.

## **1. Hospital Basic Information**

The Hospital/Account profile should capture:

- Hospital/Entity Name

- Complete address

- City/State/Region

- Phone numbers

- Email addresses

- Website, where applicable

- Key contacts

- Departments/Specialties <span class="mark">Drs name Contact no of
  cases</span> <span class="mark">No of Beds OTS</span>
  <span class="mark">Equipment list</span>

- Relevant decision-makers

- Procurement contacts

- Administration/Management contacts

- Specialties

- ***List to be defined based on the discussion with Dr Ramana & Mr
  Umesh***

## **2. Account Classification**

Each Hospital/Account should be classified using predefined values:

- **Individual**

- **Corporate**

- **Government**

- **Trust**

- **Medical College**

Additional classifications can be maintained through controlled master
data where required.

## **3. Hospital Equipment & Product Profile**

The Hospital profile should maintain information about the products and
equipment currently installed or being used at the hospital.

The system should capture:

- Products currently in use

- Principal/Brand

- Model

- Part Number, where applicable

- Own products installed

- Competitor products installed

- Installation date

- Age of installed equipment

- Quantity installed

- Location/Department

- Equipment status

- Warranty status

- AMC status

<!-- -->

- Number of Operation Theatres

- Relevant specialties/departments

- Procedure volumes, where available

- Key procedures performed

- Installed equipment

- Potential equipment requirements

The CRM should integrate with SAP B1 to provide relevant financial and
transaction information in read-only mode.

The CRM should display, where available:

- Hospital purchase history

- Previous Orders

- Open Orders

- Outstanding Receivables

- Receivables Ageing

- Invoicing history

- Other relevant transaction information

Financial information retrieved from SAP B1 should be read-only within
the CRM

# **Win / Loss Management**

When an Opportunity is closed, the Sales Exec.should be required to
record the outcome.

### **Win**

For a successful Opportunity, the system should capture:

- Order reference

- Order value

- Products/Items ordered

- Quantity

- Principal

- Customer/Dealer

- Expected invoicing information

### **Loss / Cancellation**

For a lost or cancelled Opportunity, the Sales Exec. should select a
predefined reason from a controlled dropdown.

Examples may include:

- Lost to Competitor

- Budget Constraint

- Requirement Cancelled

- Customer Deferred Purchase

- Technical Requirement Not Met

- Pricing Issue

- Product Unavailability

- Procurement Decision

- Other — with mandatory remarks

# **Implicit Follow-Up**

The CRM should identify Opportunities and Leads that have become
inactive or have not received a planned follow-up within the expected
timeframe.

Based on predefined rules, the system should generate an automated
follow-up suggestion for the Sales Exec.by way of

- Email follow-up

- WhatsApp follow-up

- Call reminder

- Meeting request

- Next-action suggestion

The Sales Exec.should review and approve the suggested communication
before it is sent.

The system should consider relevant context when preparing the draft,
such as:

- Last interaction

- Opportunity Stage

- Latest Quotation

- Customer requirement

- Pending action

- Expected closing date

- Previous communication

### **Example Workflow**

**Opportunity becomes inactive**

↓

**CRM identifies follow-up requirement**

↓

**System generates suggested follow-up**

↓

**Sales Exec.reviews/edits**

↓

**Sales Exec.approves**

↓

**Email/WhatsApp is sent or activity is created**

↓

**CRM records the activity and schedules the next follow-up**

# Overall CRM Flow

Marketing Event / Lead Source

↓

Lead Capture

↓

Region Allocation

↓

Regional Manager Assignment

↓

Sales Representative

↓

Hospital & Doctor Profiling

↓

Lead Qualification

↓

Opportunity

↓

Activities / Demo / Follow-ups / Quotations

↓

Win / Loss

↓

Order & SAP B1 Integration

↓

Invoice & Financial Reconciliation

Throughout the lifecycle, the CRM should provide a 360° view of the
Hospital, Doctors, Products, Equipment, Opportunities, Activities,
Service History, Commercial Transactions, and Sales Forecast, ensuring
that all customer-facing teams work from the same information.

**<u>Reports</u>**

Report on Lead to Opportunity conversion and Opportunity to Order
conversion

Stage wise report of the individual and for manager, his entire team
data has to be shown

Each Sales rep should take their own revenue report with net of taxes
along with the Item details and mangers should be able to take his teams
revenue data and it should be interactive report.

Travel Expense report of everyone has to be integrated and manager
should see their Teams expenses.

Each Sales rep must view their AR which is due and manager should see
their Teams AR

Users should be able to view the existing installations once they refer
to the BP Code

Dashboards should be appealing with all filters

Provision to update the target by the manger and it should be a
read-only to the user, Every user sees target vs achievement in real
time, and incentive accrued to date, driven by SAP B1 billing actuals.

• Incentive rules configured per Healthware's policy.

Role-based real-time dashboards — rep (pipeline, targets, activities),
RSM (team pipeline, funnel movement, coverage), leadership (pipeline
coverage vs target, forecast vs actual, renewal rates, consumable
attachment, tender win rates, demo conversion, branch/principal cuts).

• Every revenue-bearing figure reconciles to SAP B1

• Exportable reports

• Scheduled push of role-relevant dashboards to mobile
(daily/weekly/monthly).

**Forecasting to place PO on Principals**  
Proforma Invoices can be considered for the forecasting for the month,
similiarly Lastest Discounted Quote to be considered for the forecasting
for the next month, if there is no Discounted Quote then budgetry quote
to be considered for forecasting for the subsequent month.

**MSP Deviation Reports:**

Each RM has to view MSP deviation report in their Dashboard with further
drilldown to see the transactions.  
Each RM has to view his region wise MSP deviation report

Dashboard for RM to view Revenue for open quotations at PI level, with
further drill down to open PI quotations

Dashboard for RM to view overall open quotations Revenue (*to consider
PI & latest Discounted quotes*)

Dashboard for NSM to view the MSP deviation report by all Managers with
further drill down to transaction level

Dashboard for NSM to view the GM report by Invoiced Transactions

Dashboard for NSM to view Revenue & GM for open quotations at PI level,
with further drill down to open PI quotations

Dashboard for NSM to view overall open quotations Revenue and GM (*to
consider PI & latest Discounted quotes*)

**<u>Demos</u>**

Demo Scheduling must be done by the Sales rep:

Demo section should contain for all the principal products, for example:

Case 0: Calendar should be available 3 days from the current date for
Ultrasound products for other products there should not be any
condition.

Case1: if Sales Rep selects an Ultrasound equipment from 1<sup>st</sup>
Jan till 5<sup>th</sup> Jan for Serial No: 1001, then this
equipment(*Serial No: 1001*) should not be available for another booking
till the machine is set to available, machine can be set available when
it returns to WH or 7days from the last day of booking

Case 2: The machine should be available only after 7 Days of the Last
Booking

Case 3: If Demo schedule is extended then the dates must be extended and
from the last day of extended booking plus 7 days it should be made
available for booking

Case 4: If the machine is returned to WH then it should be made
available for next bookings

Demo booking should be very clear without any ambiguity, and it should
provide the Realtime info to the User, like where the machine is who is
the salesperson. Etc

Case 5: Once the Demo is booked it should go for an approval and
approver should be given a provision to allocate the Clinical Apps
engineer for the demo on the scheduled dates, once it is approved, a
mail should trigger to Demo Initiator, Clinical apps Er, Logistics and
WH person., approver should also be given a provision to change the
Clinical Apps engineer and also to change or add the bill of material to
the request.

Case 6: Incase of Ultrasound Demos PCPNDT is mandatory for the movement
of Goods, once it is approved mail should trigger to all stake holders
to process the PCPNDT docs along with the attachments.

Report on Demo-to-order conversion by product/branch and full
cost-per-demo

Reports on Demo (to be defined)

\*\*\*\*\*\*

Sales rep should have facility to refer to the brochures by principal
with technical specs, presentations ..etc

Creating a quote should make the Sales rep more user friendly, means, if
a quote is being generated for Delta III Pro Equipment, the moment he
selects system should display the related items of that equipment.

**<u>Reports & Dashboards</u>**

At any point of time Sales rep should know the installations, age of the
installation and other relevant info of the Hospital

This application should be web based and mobile based with AI features.

<span class="mark">The  module wise live/updated  output to be visible
in Dashboard form on Desktop/Mobile app e.g.  Sales( target Vs Orders
booked, billed, Advance prospects in hand, orders lost etc against each
model) , Prospect staging, Events calendar , Demos Scheduled etc.</span>

<span class="mark">Each qualified lead( prospect) to be tagged/mapped,
BOM line item wise & qty wise , to help in efficient forecast , as the
BOM of each prospect changes frequently till the time of order
finalisation</span>  
*<span class="mark">(Budgetry Quote / Negotiation & Proforma
Invoice)</span>*

<span class="mark">Demo Scheduled/done report in Dashboard form - Tagged
to each team member, model wise etc.</span>

**Dashboard Reports**

Target Value

Target by Principal by Qty and Value

Achievement by Qty and Value

Target Vs Achievement

Total Travel Expenditure

Cold Calls(Drill down facility)

Opportunities

Assigned Leads by event

Lead Vs Opportunities

Demos

All the above should access by individuals only and Managers shall
access their team members and National Manager can access entire Sales
Data by manager with drill down option.

Please note it should be integrated with Whats app for reminder,
quotations …etc and also It should be powered with AI features where
applicable.
