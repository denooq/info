import {createContext,useContext} from 'react';
import type {FieldChange,Value} from './types';

/**
 * Pending edits of an open GraphEditor (pencil): fields inside the editor write here instead of saving on blur.
 * «Сохранить» sends the whole set in one request; «Отмена» or closing drops it, so nothing changes.
 */
export type GraphEditorBuffer={
  value:(address:string)=>{value:Value}|undefined;
  put:(address:string,change:FieldChange,value:Value)=>void;
};
export const GraphEditorContext=createContext<GraphEditorBuffer|null>(null);
export const useGraphEditorBuffer=()=>useContext(GraphEditorContext);
