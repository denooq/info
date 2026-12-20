export type Value = string | number | boolean | null | string[];
export type UploadFailure = {name:string;message:string;kind?:string};
export type IntakeBlock = {id:string;fileId:string;fromPage:number;toPage:number;code:string;name:string|null;origin:'auto'|'user';label:string;recordId:string};
export type Entity = { id: string; [key: string]: unknown };
export type FieldState = { status: string; rule?: string; candidateId: string | null; evidenceIds: string[]; conflict?: boolean; needsReview?: boolean; tnved?: { status: string; message: string; total?: number } };
export type Candidate = { id: string; address: string; fieldId: string; entityId: string | null; value: Value; unit: string | null; valid: boolean; issues: string[]; evidenceIds: string[];rank?:number|null };
export type Evidence = { documentId: string; documentName: string; page?: number; sheet?: string; cell?: string; quote: string; kind?: string; url?: string };
export type GraphBlockValue={id:string;title:string;value:string|null;inputs:{fieldId:string;entityId:string|null;address:string;value:Value;required:boolean;label?:string}[];packages?:Entity[];containerFlag?:string;containers?:Entity[];selected?:string[];loads?:Record<string,string>};
export type CompactGraphValue={blocks?:GraphBlockValue[];graphId:string;entityId:string|null;address:string;kind:string;value:string|null;status:string;origin?:'profile'|'transport_document'|null;mirrorOf?:string|null;sameAs14?:boolean;hint?:string;evidenceIds:string[];error:string|null;inputs:{fieldId:string;entityId:string|null;address:string;value:Value;required:boolean}[];popupInputs?:{fieldId:string;entityId:string|null;address:string;value:Value;required:boolean}[];choices:{id:string;value:string;label?:string;kind?:string;unit?:string;evidenceIds:string[]}[]};
export type ProcessingError={code:string;message:string;details?:{measuredBytes?:number;limitBytes?:number;requiredWindows?:number;limitWindows?:number;providerStatus?:number;providerType?:string;providerCode?:string;providerParam?:string;providerMessage?:string;requestBytes?:number;effectiveContextBytes?:number;windowIndex?:number;mappingModel?:string;fallbackCount?:number;transportCode?:'timeout'|'dns'|'connect'|'tls'|'send'|'receive'|'network';transportErrno?:number;transportElapsedMs?:number;transportConnectMs?:number}};
export type StatutorySnapshot={version:string;hash:string;status:string;date:string;mrp:string;feeMultiplier:string;fee:string|null;vatRate:string;effectiveFrom:string;effectiveTo:string;verifiedOn:string;sources:Record<string,string>;coverage:string;goods:Record<string,{status:string;vatRate:string|null;message:string|null;sourceUrl:string}>};
export type Session = {
  createdAt: number; expiresAt: number; dataRevision: number; phase: string; csrfToken: string;
  capabilities?:{nbkRates?:boolean;graphs?:boolean;export?:boolean};
  intake?:{blocks:IntakeBlock[];pending:boolean;error:{code:string;message:string}|null};
  graphProjection?:{version:string;profile:string;dataRevision:number;editors?:CompactGraphValue[];graphs:{id:string;parentGraph:string|null;status:string;displayValue:unknown;entries:{fieldId:string;entityId:string|null;address:string;value:Value;status:string;required:boolean;placeholder:string|null;evidenceIds:string[]}[]}[]};
  migrationNotices?:{id:string;message:string;changes:{address:string;previous:Value;current:Value}[];sources:Record<string,string>}[];
  reviewValidation?:Session['validation'];calculationValidation?:Session['validation'];
  /** «Опросник» tab and the access to the tabs, both computed by the server (Facts). */
  questions?:Question[];access?:TabAccess;
  exchangeRates?:{date:string;url:string;status:string;error:{code:string;message:string}|null;missingCurrencies:string[];protectedManual:string[];retrievedAt:number|null};
  draft: { declaration: Record<string, Value>; keden: Record<string, Value>; parties: Entity[]; goods: Entity[]; transports: Entity[]; documents: Entity[]; costs: Entity[]; rates: Entity[]; payments: Entity[]; containers?: Entity[]; packages?: Entity[]; sourceLines: Record<string, { id: string; quote?: string; origin: string; evidenceId?: string }>; fieldStates: Record<string, FieldState>;statutoryRules?:StatutorySnapshot;invalidInputs?:Record<string,{raw:string;message:string}> };
  documents: { id: string; name: string; mime: string; size: number; pages: number; status: string; groupId?:string|null;documentKind?:string|null;classifierVersion?:string|null;error?: { code: string; message: string } | null }[];
  jobs: { id: string; kind: string; documentId?: string; status: string; attempts?: number; nextAttemptAt?: number | null; error?: ProcessingError | null }[];
  candidates: Record<string, Candidate>; evidence: Record<string, Evidence>; mappingIssues?: { message: string }[];
  graphMappingOutcome?: 'idle'|'running'|'completed'|'completed_with_errors'|'failed';
  graphMappingPromptVersion?: string|null;
  graphMappingFailures?: {code:string;window?:number;requestBytes?:number;mappingModel?:string;promptVersion?:string;providerStatus?:number;providerType?:string;providerCode?:string;providerParam?:string;providerMessage?:string;transportCode?:'timeout'|'dns'|'connect'|'tls'|'send'|'receive'|'network';transportErrno?:number;transportElapsedMs?:number;transportConnectMs?:number;diagnostics?:{schemaStage?:string;schemaKeyword?:string;schemaMissingProperties?:string[];schemaAdditionalProperties?:string[];schemaExpectedType?:string[];schemaActualType?:string;schemaAllowedValues?:string[];dataPath?:(string|number)[];jsonErrorCode?:number}}[];
  error: ProcessingError | null;
  mappingWindowProgress?: { completed: number; lastWindow?: { index?: number; count?: number } | null; contextRequestsServed?: number; calls?: number; attemptedCalls?: number; repairs?: number; inputBytes?: number; contextFallbacks?:number; effectiveContextBytes?:number; lastFailure?:ProcessingError['details'] };
  ready: boolean; calculation: unknown;
  validation: { valid: boolean; count: number; blocking?: number; warnings?: number; errors: { address: string; code: string; message: string;graphId?:string;severity?:'blocking'|'warning';rule?:string }[] };
  limits: { session_ttl: number; max_files: number; max_file_bytes: number; max_session_bytes: number; max_pages: number };
};
export type Condition = boolean | { op: string; field?: string; value?: unknown; args?: Condition[]; arg?: Condition };
export type Field = { id: string; key: string; scope: string; label: string; type: string; acquisition: string[]; requiredWhen: Condition; validWhen: { op: string; value?: unknown }[]; fixedValue?: Value; values?: string[]; unit?: string; section?: string; dtGraphs: string[]; dtsFields?: string[] };
export type Graph = {id:string;title:string;parentGraph:string|null;scope:string;fieldBindings:string[];fillMode:string;calculationStage:string;emptyState:string;requiredWhen:boolean;entityRole?:string;countryNameFrom?:string};
export type Registry = { fields: { fields: Field[]; scopes: Record<string, { collection: string | null }>; requiredDocuments?:{kind:string;label:string;name:string}[] }; catalogs: { lists: Record<string, { code: string; label: string }[]>; fieldCatalogs: Record<string, string> };graphs?:{version:string;graphs:Graph[]};editors?:{version:string;graphs:{graphId:string;editorKind:string;visibleInputs:string[];hint?:string}[]} };
export type FieldChange = { fieldId: string; entityId: string | null; value?: Value; candidateId?: string; requiredDocumentKind?:string;recordKind?:string;recordId?:string;recordFileId?:string;graphId?:string;mirror?:boolean };

/** A question of the «Опросник» tab (UI-12): answers, dependent graphs, the answer and its source. */
export type Question={key:string;fact:string;group:'declaration'|'goods'|'dts';goodsId:string|null;question:string;number?:string;options:{value:string;label:string}[];graphs:string[];value:string|null;source:'document'|'user'|'default'|null;evidenceIds:string[];available:boolean;excludes:Record<string,string[]>};
export type TabAccess={questions:'locked'|'wait'|'ok';graphs:'open'|'locked';reason:string|null};
